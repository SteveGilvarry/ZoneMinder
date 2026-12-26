/*
 * This file is part of the ZoneMinder Project. See AUTHORS file for Copyright information
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

#include "zm_camera_test.h"

#include "zm_ffmpeg_decoder.h"
#include "zm_image.h"
#include "zm_logger.h"
#include "zm_utils.h"
#include "url.hpp"

extern "C" {
#include <libavutil/opt.h>
#include <libavutil/pixdesc.h>
#include <libswscale/swscale.h>
}

#include <algorithm>
#include <array>
#include <atomic>
#include <cmath>
#include <functional>
#include <istream>
#include <mutex>
#include <nlohmann/json.hpp>
#include <optional>
#include <ostream>
#include <thread>
#include <vector>

namespace {

using Clock = std::chrono::steady_clock;

constexpr int kJpegLongSide = 960;
constexpr int kJpegQuality = 80;

// Pictures are compared at this size, in grey
constexpr int kThumbWidth = 32;
constexpr int kThumbHeight = 18;
// Below this spread of grey levels, out of 255, a picture is too even to compare
constexpr double kMinSpread = 8;
// On six real cameras at night, a camera's large and small streams gave 0.93 or
// more, and two different cameras 0.44 or less. A small stream with the sides
// of the picture cut off gives about 0.7.
constexpr double kMinCorrelation = 0.5;

// An open stream. Every read ends at the deadline.
class Input {
 public:
  Input() = default;
  ~Input() {
    if (format_)
      avformat_close_input(&format_);
  }
  Input(const Input &) = delete;
  Input &operator=(const Input &) = delete;

  void SetDeadline(Clock::time_point deadline) { deadline_ = deadline; }
  // Ends reads early once set
  void SetStop(const std::atomic<bool> *stop) { stop_ = stop; }

  // Connects as zmc does with the method set to TCP. Returns the reason it
  // failed, or "".
  std::string Open(const CameraTestLink &link) {
    host_ = Host(link.url);
    const std::string url = link.username.empty() ? link.url : UrlWithCredentials(link.url, link.username, link.password);

    AVDictionary *options = nullptr;
    SetRtspTransport(&options, link.url, "rtpRtsp");
    // Cameras sign their own certificates. FFmpeg refuses those since version 9
    av_dict_set(&options, "tls_verify", "0", 0);
    // What is read over HTTP can be a playlist, or a description of a stream
    // that is somewhere else
    if (StartsWith(StringToLower(link.url), "http"))
      av_dict_set(&options, "protocol_whitelist", "http,https,tcp,tls,httpproxy,crypto,data", 0);

    format_ = avformat_alloc_context();
    if (!format_) {
      av_dict_free(&options);
      return "failed";
    }
    format_->interrupt_callback = {Interrupt, this};
    format_->opaque = this;
    open_ = format_->io_open;
    format_->io_open = OpenPart;
    // zmc also sets AVFMT_FLAG_NOBUFFER. That throws away what was read to find
    // the streams, and the test would wait for the camera's next key frame.
    // Frees and clears format_ when it fails
    int ret = avformat_open_input(&format_, url.c_str(), nullptr, &options);
    av_dict_free(&options);
    if (ret >= 0 and MovedHttp())
      moved_ = true;
    if (moved_) {
      Debug(1, "Camera test: the camera redirects to another host");
      return "camera_error";
    }
    if (ret < 0 and Clock::now() >= deadline_)
      return "no_answer";
    if (ret < 0) {
      Debug(1, "Camera test: unable to open the stream: %s", av_make_error_string(ret).c_str());
      return CameraTestReason(ret);
    }
    return "";
  }

  // Finds the first video stream and the first audio stream
  bool FindStreams() {
    if (avformat_find_stream_info(format_, nullptr) < 0)
      return false;
    for (unsigned int i = 0; i < format_->nb_streams; i++) {
      AVStream *stream = format_->streams[i];
      if (!video_ and is_video_stream(stream))
        video_ = stream;
      else if (!audio_ and is_audio_stream(stream))
        audio_ = stream;
    }
    return video_ != nullptr;
  }

  // The next video packet. False at the end of the stream, on an error or at
  // the deadline.
  bool Read(AVPacket *packet) {
    while (true) {
      av_packet_unref(packet);
      // Interrupt() is not asked when the data is already there
      if (Interrupt(this) or av_read_frame(format_, packet) < 0)
        return false;
      // What was read of a packet when time ran out
      if ((packet->flags & AV_PKT_FLAG_CORRUPT) and Interrupt(this))
        return false;
      if (packet->stream_index == video_->index)
        return true;
    }
  }

  const AVStream *Video() const { return video_; }
  const AVStream *Audio() const { return audio_; }

 private:
  // FFmpeg calls this before and while it waits for the network.
  // An RTSP redirect changes the URL of the stream and connects again with the
  // same login, so it is stopped here, before anything is sent. FFmpeg has no
  // option for that.
  static int Interrupt(void *opaque) {
    Input *input = static_cast<Input *>(opaque);
    if (input->format_ and input->format_->url and input->Moved(input->format_->url))
      input->moved_ = true;
    return input->moved_ or (input->stop_ and *input->stop_) or Clock::now() >= input->deadline_;
  }

  // FFmpeg calls this to open the link, and each part of a playlist
  static int OpenPart(AVFormatContext *format, AVIOContext **io, const char *url, int flags, AVDictionary **options) {
    Input *input = static_cast<Input *>(format->opaque);
    if (input->Moved(url)) {
      input->moved_ = true;
      return AVERROR(EACCES);
    }
    return input->open_(format, io, url, flags, options);
  }

  static std::string Host(const std::string &url) {
    try {
      return Url(url).host();
    } catch (const Url::parse_error &) {
      return "";
    }
  }

  bool Moved(const std::string &url) const { return Host(url) != host_; }

  // FFmpeg forgets the login on an HTTP redirect, but it does follow it. The
  // demuxer's URL stays the same; the connection knows where it ended up.
  bool MovedHttp() const {
    uint8_t *location = nullptr;
    if (!format_->pb or av_opt_get(format_->pb, "location", AV_OPT_SEARCH_CHILDREN, &location) < 0 or !location)
      return false;
    const std::string url(reinterpret_cast<const char *>(location));
    av_free(location);
    return !url.empty() and Moved(url);
  }

  std::string host_;
  bool moved_ = false;
  decltype(AVFormatContext::io_open) open_ = nullptr;
  AVFormatContext *format_ = nullptr;
  AVStream *video_ = nullptr;
  AVStream *audio_ = nullptr;
  Clock::time_point deadline_ = Clock::time_point::max();
  const std::atomic<bool> *stop_ = nullptr;
};

// Frames a second from a list of times in seconds, in any order. A camera's
// clock can jump when its first RTCP report arrives, so a gap far longer than
// the usual one is left out.
double Rate(std::vector<double> times) {
  std::sort(times.begin(), times.end());
  std::vector<double> gaps;
  for (size_t i = 1; i < times.size(); i++) {
    if (times[i] > times[i - 1])
      gaps.push_back(times[i] - times[i - 1]);
  }
  if (gaps.empty())
    return 0;
  std::sort(gaps.begin(), gaps.end());
  const double longest = gaps[gaps.size() / 2] * 5;
  double sum = 0;
  size_t count = 0;
  for (double gap : gaps) {
    if (gap > longest)
      break;
    sum += gap;
    count++;
  }
  return count / sum;
}

struct Thumb {
  Clock::time_point taken;
  std::array<uint8_t, kThumbWidth * kThumbHeight> grey;
};

std::optional<Thumb> MakeThumb(const AVFrame *frame) {
  SwsContext *scale = sws_getContext(frame->width, frame->height, static_cast<AVPixelFormat>(frame->format),
                                     kThumbWidth, kThumbHeight, AV_PIX_FMT_GRAY8, SWS_AREA, nullptr, nullptr, nullptr);
  if (!scale)
    return std::nullopt;
  Thumb thumb;
  thumb.taken = Clock::now();
  uint8_t *planes[4] = {thumb.grey.data(), nullptr, nullptr, nullptr};
  int linesizes[4] = {kThumbWidth, 0, 0, 0};
  sws_scale(scale, frame->data, frame->linesize, 0, frame->height, planes, linesizes);
  sws_freeContext(scale);
  return thumb;
}

CameraTestView CompareThumbs(const Thumb &a, const Thumb &b) {
  const double size = a.grey.size();
  double mean_a = 0, mean_b = 0;
  for (size_t i = 0; i < a.grey.size(); i++) {
    mean_a += a.grey[i] / size;
    mean_b += b.grey[i] / size;
  }
  double var_a = 0, var_b = 0, both = 0;
  for (size_t i = 0; i < a.grey.size(); i++) {
    var_a += (a.grey[i] - mean_a) * (a.grey[i] - mean_a) / size;
    var_b += (b.grey[i] - mean_b) * (b.grey[i] - mean_b) / size;
    both += (a.grey[i] - mean_a) * (b.grey[i] - mean_b) / size;
  }
  const double spread_a = std::sqrt(var_a), spread_b = std::sqrt(var_b);
  if (spread_a < kMinSpread or spread_b < kMinSpread)
    return CameraTestView::Unclear;
  const double correlation = both / (spread_a * spread_b);
  Debug(1, "Camera test: the pictures correlate %.2f", correlation);
  return correlation < kMinCorrelation ? CameraTestView::Different : CameraTestView::Same;
}

// One of the streams being held, read by a thread of its own
struct Held {
  std::string reason;
  int key_frame_gap = 0;
  std::vector<Thumb> thumbs;  // of its key frames
};

// What the threads share. It ends when time is up or when a stream fails.
struct Holding {
  explicit Holding(size_t links) : waiting(links) {}
  std::atomic<size_t> waiting;  // streams that have not started
  std::atomic<bool> stop{false};
  std::mutex mutex;
  int failed = -1;  // the first to fail

  void Fail(int index) {
    std::lock_guard<std::mutex> lock(mutex);
    if (!stop and failed < 0)
      failed = index;
    stop = true;
  }
};

void Hold(int index, const CameraTestLink &link, const CameraTestLimits &limits, Holding &holding, Held &held) {
  const Clock::time_point start = Clock::now();
  Input input;
  input.SetStop(&holding.stop);
  input.SetDeadline(start + limits.connect);
  held.reason = input.Open(link);
  if (!held.reason.empty()) {
    holding.Fail(index);
    return;
  }
  input.SetDeadline(start + limits.picture);
  if (!input.FindStreams()) {
    held.reason = "no_picture";
    holding.Fail(index);
    return;
  }

  FFmpeg_Decoder decoder;
  FFmpeg_Decoder::Options options;
  options.label = "the camera test";
  decoder.Open(input.Video(), options);
  av_packet_ptr packet{av_packet_alloc()};
  av_frame_ptr frame;
  bool started = false;
  int since_key = 0;
  while (input.Read(packet.get())) {
    if (packet->flags & AV_PKT_FLAG_KEY) {
      held.key_frame_gap = std::max(held.key_frame_gap, since_key);
      since_key = 0;
      // Key frames alone are enough to compare the views, and cost little
      if (decoder.IsOpen() and decoder.Send(packet.get()) > 0 and decoder.Send(nullptr) >= 0
          and decoder.Receive(frame) > 0) {
        if (std::optional<Thumb> thumb = MakeThumb(frame.get()))
          held.thumbs.push_back(*thumb);
      }
      if (decoder.IsOpen())
        decoder.Flush();
      if (!started)
        holding.waiting--;
      started = true;
    }
    if (started) {
      since_key++;
      input.SetDeadline(Clock::now() + limits.idle);
    }
  }
  held.key_frame_gap = std::max(held.key_frame_gap, since_key);
  if (!holding.stop) {
    held.reason = started ? "no_answer" : "no_picture";
    holding.Fail(index);
  }
}

}  // namespace

std::string CameraTestReason(int averror) {
  switch (averror) {
    case AVERROR_HTTP_UNAUTHORIZED:
    case AVERROR_HTTP_FORBIDDEN:
      return "login";
    case AVERROR_HTTP_NOT_FOUND:
      return "not_found";
    case AVERROR_EXIT:  // our own deadline
    case AVERROR(ECONNREFUSED):
    case AVERROR(ETIMEDOUT):
    case AVERROR(EHOSTUNREACH):
    case AVERROR(ENETUNREACH):
    case AVERROR(EHOSTDOWN):
      return "no_answer";
    default:
      return "camera_error";
  }
}

std::string CameraTestJpeg(const AVFrame *frame) {
  const int longest = std::max(frame->width, frame->height);
  int width = frame->width;
  int height = frame->height;
  if (longest > kJpegLongSide) {
    width = std::max(1, static_cast<int>(int64_t{width} * kJpegLongSide / longest));
    height = std::max(1, static_cast<int>(int64_t{height} * kJpegLongSide / longest));
  }
  Image image(frame, width, height);
  // A JPEG of noise can be larger than its pixels
  std::string jpeg(static_cast<size_t>(width) * height * 4 + 64 * 1024, '\0');
  size_t size = 0;
  if (!image.EncodeJpeg(reinterpret_cast<JOCTET *>(&jpeg[0]), jpeg.size(), &size, kJpegQuality))
    return "";
  jpeg.resize(size);
  return jpeg;
}

CameraTestStream CameraTestOpen(const CameraTestLink &link, const CameraTestLimits &limits) {
  CameraTestStream result;
  const Clock::time_point start = Clock::now();

  Input input;
  input.SetDeadline(start + limits.connect);
  result.reason = input.Open(link);
  if (!result.reason.empty())
    return result;

  input.SetDeadline(start + limits.picture);
  result.reason = "no_picture";
  if (!input.FindStreams())
    return result;
  result.codec = avcodec_get_name(input.Video()->codecpar->codec_id);
  if (input.Audio())
    result.audio = avcodec_get_name(input.Audio()->codecpar->codec_id);

  FFmpeg_Decoder decoder;
  FFmpeg_Decoder::Options options;
  options.label = "the camera test";
  if (!decoder.Open(input.Video(), options)) {
    result.reason = "unsupported";
    return result;
  }

  av_packet_ptr packet{av_packet_alloc()};
  av_frame_ptr frame;
  bool have_picture = false;
  std::vector<double> stamps;    // by the camera's clock
  std::vector<double> arrivals;  // by ours
  Clock::time_point first_packet;

  // Reads for the length of a measurement, and on until there is a picture
  while (input.Read(packet.get())) {
    if (arrivals.empty()) {
      if (!(packet->flags & AV_PKT_FLAG_KEY))
        continue;
      first_packet = Clock::now();
    }
    arrivals.push_back(std::chrono::duration<double>(Clock::now() - first_packet).count());
    if (packet->pts != AV_NOPTS_VALUE)
      stamps.push_back(packet->pts * av_q2d(input.Video()->time_base));

    if (!have_picture and decoder.Send(packet.get()) >= 0)
      have_picture = decoder.Receive(frame) > 0;
    if (have_picture and Clock::now() - first_packet >= limits.measure)
      break;
  }
  // The end of a short clip: the decoder still holds pictures
  if (!have_picture and decoder.Send(nullptr) >= 0)
    have_picture = decoder.Receive(frame) > 0;
  if (!have_picture)
    return result;

  result.width = frame->width;
  result.height = frame->height;
  const AVPixFmtDescriptor *format = av_pix_fmt_desc_get(static_cast<AVPixelFormat>(frame->format));
  result.bits = format ? format->comp[0].depth : 0;
  result.fps = Rate(stamps);
  if (result.fps <= 0)
    result.fps = Rate(arrivals);
  result.jpeg = CameraTestJpeg(frame.get());
  result.reason = "";
  return result;
}

CameraTestView CameraTestCompare(const AVFrame *a, const AVFrame *b) {
  const std::optional<Thumb> thumb_a = MakeThumb(a), thumb_b = MakeThumb(b);
  return thumb_a and thumb_b ? CompareThumbs(*thumb_a, *thumb_b) : CameraTestView::Unclear;
}

CameraTestHold CameraTestHoldOpen(const std::vector<CameraTestLink> &links, const CameraTestLimits &limits) {
  Holding holding(links.size());
  std::vector<Held> held(links.size());
  std::vector<std::thread> threads;
  for (size_t i = 0; i < links.size(); i++)
    threads.emplace_back(Hold, static_cast<int>(i), std::cref(links[i]), std::cref(limits), std::ref(holding),
                         std::ref(held[i]));

  // A stream that does not start fails by itself, so this wait ends
  std::optional<Clock::time_point> all_started;
  while (!holding.stop) {
    if (!all_started and holding.waiting == 0)
      all_started = Clock::now();
    if (all_started and Clock::now() - *all_started >= limits.hold)
      break;
    std::this_thread::sleep_for(std::chrono::milliseconds(20));
  }
  holding.stop = true;
  for (std::thread &thread : threads)
    thread.join();

  CameraTestHold result;
  result.failed = holding.failed;
  if (result.failed >= 0)
    result.reason = held[result.failed].reason;
  if (!held.empty())
    result.key_frame_gap = held[0].key_frame_gap;
  if (held.size() > 1) {
    // The two taken closest together, so that something moving matters least
    auto closest = Clock::duration::max();
    for (const Thumb &a : held[0].thumbs) {
      for (const Thumb &b : held[1].thumbs) {
        const auto apart = a.taken > b.taken ? a.taken - b.taken : b.taken - a.taken;
        if (apart < closest) {
          closest = apart;
          result.view = CompareThumbs(a, b);
        }
      }
    }
  }
  return result;
}

int CameraTestRun(std::istream &in, std::ostream &out) {
  std::string step;
  std::vector<CameraTestLink> links;
  try {
    const nlohmann::json request = nlohmann::json::parse(in);
    step = request.at("step").get<std::string>();
    const std::string username = request.value("username", "");
    const std::string password = request.value("password", "");
    for (const std::string &url : request.at("urls").get<std::vector<std::string>>())
      links.push_back({url, username, password});
  } catch (const nlohmann::json::exception &) {
    // what() can quote the input, and with it the login
    return 1;
  }
  const size_t most = step == "open" ? 1 : step == "hold" ? 2 : 0;
  if (links.empty() or links.size() > most)
    return 1;

  // FFmpeg opens files and much else, so the scheme is checked here as well as
  // by the caller
  for (const CameraTestLink &link : links) {
    const std::string scheme = StringToLower(link.url.substr(0, link.url.find("://")));
    if (scheme != "rtsp" and scheme != "rtsps" and scheme != "http" and scheme != "https") {
      out << nlohmann::json{{"reason", "address"}} << "\n";
      return 0;
    }
  }

  if (step == "open") {
    const CameraTestStream stream = CameraTestOpen(links[0], CameraTestLimits());
    out << nlohmann::json{{"reason", stream.reason}, {"width", stream.width}, {"height", stream.height},
                          {"bits", stream.bits}, {"fps", stream.fps}, {"codec", stream.codec},
                          {"audio", stream.audio}, {"jpeg_bytes", stream.jpeg.size()}}
        << "\n" << stream.jpeg;
  } else {
    const CameraTestHold held = CameraTestHoldOpen(links, CameraTestLimits());
    const char *view = held.view == CameraTestView::Same ? "same"
                       : held.view == CameraTestView::Different ? "different" : "unclear";
    out << nlohmann::json{{"reason", held.reason}, {"failed", held.failed}, {"view", view},
                          {"key_frame_gap", held.key_frame_gap}}
        << "\n";
  }
  out.flush();
  return 0;
}
