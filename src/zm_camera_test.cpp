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
#include "url.hpp"

extern "C" {
#include <libavutil/opt.h>
#include <libavutil/pixdesc.h>
}

#include <algorithm>
#include <vector>

namespace {

using Clock = std::chrono::steady_clock;

constexpr int kJpegLongSide = 960;
constexpr int kJpegQuality = 80;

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

  // Connects as zmc does with the method set to TCP. Returns the reason it
  // failed, or "".
  std::string Open(const CameraTestLink &link) {
    std::string url = link.url;
    host_ = Host(url);
    if (!link.username.empty()) {
      try {
        Url parsed(url);
        parsed.user_info(link.username + ":" + link.password);
        url = parsed.str();
      } catch (const Url::parse_error &) {
        // what() can hold the login, so it is not logged
        return "address";
      }
    }

    AVDictionary *options = nullptr;
    SetRtspTransport(&options, link.url, "rtpRtsp");

    format_ = avformat_alloc_context();
    if (!format_) {
      av_dict_free(&options);
      return "failed";
    }
    format_->interrupt_callback = {Interrupt, this};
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
      if (Clock::now() >= deadline_ or av_read_frame(format_, packet) < 0)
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
    return input->moved_ or Clock::now() >= input->deadline_;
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
  AVFormatContext *format_ = nullptr;
  AVStream *video_ = nullptr;
  AVStream *audio_ = nullptr;
  Clock::time_point deadline_ = Clock::time_point::max();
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
