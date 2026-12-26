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

#include "zm_catch2.h"

#include "zm_camera_test.h"
#include "zm_image.h"
#include "zm_tcp_server.h"

extern "C" {
#include <libavutil/error.h>
}

#include <cstring>
#include <filesystem>
#include <fstream>
#include <functional>
#include <iterator>
#include <mutex>
#include <nlohmann/json.hpp>
#include <sstream>
#include <string>
#include <vector>

using namespace std::chrono_literals;
using Catch::Matchers::WithinAbs;

namespace {

CameraTestLink Clip(const std::string &name) {
  return {(std::filesystem::path(ZM_SOURCE_DIR) / "tests" / "data" / "mp4" / name).string(), "", ""};
}

CameraTestLimits Quick() {
  CameraTestLimits limits;
  limits.connect = 2s;
  limits.picture = 3s;
  limits.hold = 1s;
  return limits;
}

// Answers each RTSP or HTTP request with what reply returns, and keeps them
class ScriptedServer : public TcpServer {
 public:
  explicit ScriptedServer(std::function<std::string(const std::string &)> reply) : reply_(std::move(reply)) { Run(); }
  ~ScriptedServer() override { Shutdown(); }

  int Count(const std::string &text) const {
    std::lock_guard<std::mutex> lock(mutex_);
    int count = 0;
    for (const std::string &request : requests_)
      count += request.find(text) != std::string::npos;
    return count;
  }
  std::string Url(const std::string &scheme, const std::string &host = "127.0.0.1") const {
    return scheme + "://" + host + ":" + std::to_string(Port()) + "/live";
  }

 protected:
  void Serve(int client) override {
    std::string pending;
    while (!stop_) {
      pollfd waiting = {client, POLLIN, 0};
      if (::poll(&waiting, 1, 50) <= 0)
        continue;
      char data[2048];
      ssize_t bytes = ::recv(client, data, sizeof(data), 0);
      if (bytes <= 0)
        return;
      pending.append(data, bytes);
      size_t end;
      while ((end = pending.find("\r\n\r\n")) != std::string::npos) {
        const std::string request = pending.substr(0, end + 2);
        pending.erase(0, end + 4);
        {
          std::lock_guard<std::mutex> lock(mutex_);
          requests_.push_back(request);
        }
        const std::string answer = reply_(request);
        ::send(client, answer.data(), answer.size(), MSG_NOSIGNAL);
        if (answer.find("Connection: close") != std::string::npos)
          return;
      }
    }
  }

 private:
  std::function<std::string(const std::string &)> reply_;
  mutable std::mutex mutex_;
  std::vector<std::string> requests_;
};

std::string Rtsp(const std::string &request, const std::string &status, const std::string &headers = "") {
  size_t at = request.find("CSeq: ");
  const std::string cseq = request.substr(at, request.find("\r\n", at) - at);
  return "RTSP/1.0 " + status + "\r\n" + cseq + "\r\n" + headers + "\r\n";
}

const std::string kDigest = "WWW-Authenticate: Digest realm=\"cam\", nonce=\"abc123\"\r\n";

// Allows OPTIONS without a login, as cameras do, and refuses the rest
std::string RefuseLogin(const std::string &request) {
  if (request.rfind("OPTIONS", 0) == 0)
    return Rtsp(request, "200 OK", "Public: DESCRIBE, SETUP, PLAY\r\n");
  return Rtsp(request, "401 Unauthorized", kDigest);
}

// A clip as an HTTP reply
std::string Mp4Reply() {
  std::ifstream file(Clip("sidx-moof.mp4").url, std::ios::binary);
  const std::string body{std::istreambuf_iterator<char>(file), std::istreambuf_iterator<char>()};
  return "HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Type: video/mp4\r\nContent-Length: "
         + std::to_string(body.size()) + "\r\n\r\n" + body;
}

std::string HttpRedirect(const std::string &location) {
  return "HTTP/1.1 302 Found\r\nContent-Length: 0\r\nLocation: " + location + "\r\n\r\n";
}

}  // namespace

TEST_CASE("CameraTestOpen measures a stream", "[camera_test]") {
  SECTION("H.265 without sound") {
    CameraTestStream stream = CameraTestOpen(Clip("hevc-gop.mp4"), Quick());
    CHECK(stream.reason == "");
    CHECK(stream.width == 160);
    CHECK(stream.height == 120);
    CHECK(stream.bits == 8);
    CHECK(stream.codec == "hevc");
    CHECK(stream.audio == "");
    CHECK_THAT(stream.fps, WithinAbs(25.0, 0.5));
    CHECK(stream.jpeg.substr(0, 2) == "\xFF\xD8");
  }
  SECTION("10-bit") {
    CameraTestStream stream = CameraTestOpen(Clip("ten-bit.mp4"), Quick());
    CHECK(stream.reason == "");
    CHECK(stream.bits == 10);
    CHECK_THAT(stream.fps, WithinAbs(10.0, 0.5));
  }
  SECTION("pictures that arrive out of order") {
    CHECK_THAT(CameraTestOpen(Clip("bframes.mp4"), Quick()).fps, WithinAbs(10.0, 0.5));
  }
  SECTION("with sound") {
    CameraTestStream stream = CameraTestOpen(Clip("sidx-moof.mp4"), Quick());
    CHECK(stream.codec == "h264");
    CHECK(stream.audio == "aac");
  }
}

TEST_CASE("CameraTestJpeg shrinks a large picture", "[camera_test]") {
  av_frame_ptr frame{av_frame_alloc()};
  frame->format = AV_PIX_FMT_YUV420P;
  frame->width = 3840;
  frame->height = 2160;
  REQUIRE(av_frame_get_buffer(frame.get(), 32) == 0);
  memset(frame->data[0], 90, static_cast<size_t>(frame->linesize[0]) * 2160);
  memset(frame->data[1], 128, static_cast<size_t>(frame->linesize[1]) * 1080);
  memset(frame->data[2], 128, static_cast<size_t>(frame->linesize[2]) * 1080);

  const std::string jpeg = CameraTestJpeg(frame.get());
  Image image;
  REQUIRE(image.DecodeJpeg(reinterpret_cast<const JOCTET *>(jpeg.data()), jpeg.size(),
                           ZM_COLOUR_RGB32, ZM_SUBPIX_ORDER_RGBA));
  CHECK(image.Width() == 960);
  CHECK(image.Height() == 540);
}

TEST_CASE("CameraTestReason sorts FFmpeg errors", "[camera_test]") {
  CHECK(CameraTestReason(AVERROR_HTTP_UNAUTHORIZED) == "login");
  CHECK(CameraTestReason(AVERROR_HTTP_FORBIDDEN) == "login");
  CHECK(CameraTestReason(AVERROR_HTTP_NOT_FOUND) == "not_found");
  CHECK(CameraTestReason(AVERROR(ECONNREFUSED)) == "no_answer");
  CHECK(CameraTestReason(AVERROR(ETIMEDOUT)) == "no_answer");
  CHECK(CameraTestReason(AVERROR(EHOSTUNREACH)) == "no_answer");
  CHECK(CameraTestReason(AVERROR_EXIT) == "no_answer");
  CHECK(CameraTestReason(AVERROR_HTTP_OTHER_4XX) == "camera_error");
  CHECK(CameraTestReason(AVERROR_HTTP_SERVER_ERROR) == "camera_error");
}

TEST_CASE("CameraTestOpen gives up on a camera that says nothing", "[camera_test]") {
  SilentServer camera;
  CameraTestLimits limits = Quick();
  limits.connect = 300ms;
  const auto start = std::chrono::steady_clock::now();
  CameraTestStream stream = CameraTestOpen(
      {"rtsp://127.0.0.1:" + std::to_string(camera.Port()) + "/live", "", ""}, limits);
  CHECK(stream.reason == "no_answer");
  CHECK(std::chrono::steady_clock::now() - start < 2s);
}

TEST_CASE("CameraTestOpen tries a refused login once", "[camera_test]") {
  ScriptedServer camera(RefuseLogin);
  CHECK(CameraTestOpen({camera.Url("rtsp"), "admin", "wrong"}, Quick()).reason == "login");
  CHECK(camera.Count("DESCRIBE") == 2);
  CHECK(camera.Count("Authorization:") == 1);
}

TEST_CASE("CameraTestOpen reports a missing stream", "[camera_test]") {
  ScriptedServer camera([](const std::string &request) { return Rtsp(request, "404 Not Found"); });
  CHECK(CameraTestOpen({camera.Url("rtsp"), "admin", "secret"}, Quick()).reason == "not_found");
}

TEST_CASE("CameraTestOpen sends a login with punctuation unchanged", "[camera_test]") {
  ScriptedServer camera([](const std::string &request) {
    return Rtsp(request, "401 Unauthorized", "WWW-Authenticate: Basic realm=\"cam\"\r\n");
  });
  CameraTestOpen({camera.Url("rtsp"), "ad'min", "p@ss:w/r %d"}, Quick());
  CHECK(camera.Count("Authorization: Basic YWQnbWluOnBAc3M6dy9yICVk\r\n") == 1);
}

TEST_CASE("CameraTestOpen does not follow an RTSP redirect to another host", "[camera_test]") {
  ScriptedServer other(RefuseLogin);
  ScriptedServer camera([&](const std::string &request) {
    if (request.find("Authorization:") != std::string::npos)
      return Rtsp(request, "302 Moved Temporarily", "Location: " + other.Url("rtsp", "localhost") + "\r\n");
    return RefuseLogin(request);
  });
  CHECK(CameraTestOpen({camera.Url("rtsp"), "admin", "secret"}, Quick()).reason == "camera_error");
  CHECK(camera.Count("Authorization:") == 1);
  CHECK(other.Count("RTSP/1.0") == 0);
}

TEST_CASE("CameraTestOpen shows nothing from an HTTP redirect to another host", "[camera_test]") {
  ScriptedServer other([](const std::string &) { return Mp4Reply(); });
  ScriptedServer camera([&](const std::string &) { return HttpRedirect(other.Url("http", "localhost")); });
  CameraTestStream stream = CameraTestOpen({camera.Url("http"), "admin", "secret"}, Quick());
  CHECK(stream.reason == "camera_error");
  CHECK(stream.jpeg == "");
  CHECK(camera.Count("GET") == 1);
  CHECK(other.Count("Authorization:") == 0);
}

TEST_CASE("CameraTestOpen follows an HTTP redirect within the camera", "[camera_test]") {
  ScriptedServer camera([](const std::string &request) {
    return request.find("GET /live") == 0 ? HttpRedirect("/video") : Mp4Reply();
  });
  CameraTestStream stream = CameraTestOpen({camera.Url("http"), "", ""}, Quick());
  CHECK(stream.reason == "");
  CHECK(stream.width == 160);
}

TEST_CASE("CameraTestOpen reads a playlist from the camera only", "[camera_test]") {
  const auto playlist = [](const std::string &segment) {
    const std::string body = "#EXTM3U\n#EXT-X-VERSION:7\n#EXT-X-TARGETDURATION:5\n#EXTINF:5,\n" + segment + "\n#EXT-X-ENDLIST\n";
    return "HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Type: application/vnd.apple.mpegurl\r\nContent-Length: "
           + std::to_string(body.size()) + "\r\n\r\n" + body;
  };
  ScriptedServer other([](const std::string &) { return Mp4Reply(); });
  std::string segment;
  ScriptedServer camera([&](const std::string &request) {
    return request.find("GET /live") == 0 ? playlist(segment) : Mp4Reply();
  });

  SECTION("a segment on the camera") {
    segment = "/seg.mp4";
    CHECK(CameraTestOpen({camera.Url("http") + ".m3u8", "", ""}, Quick()).reason == "");
  }
  SECTION("a segment on another host") {
    segment = "http://localhost:" + std::to_string(other.Port()) + "/seg.mp4";
    CameraTestStream stream = CameraTestOpen({camera.Url("http") + ".m3u8", "", ""}, Quick());
    CHECK(stream.reason == "camera_error");
    CHECK(stream.jpeg == "");
    CHECK(other.Count("GET") == 0);
  }
}

TEST_CASE("CameraTestOpen takes a link with an empty query part", "[camera_test]") {
  ScriptedServer camera(RefuseLogin);
  CHECK(CameraTestOpen({camera.Url("rtsp") + "?b=1&", "admin", "wrong"}, Quick()).reason == "login");
  CHECK(camera.Count("/live?b=1& RTSP") > 0);
}

namespace {

// A picture of 8 by 5 blocks. Each seed gives another scene.
av_frame_ptr Scene(int width, int height, unsigned int seed, bool mirrored = false, int contrast = 100) {
  int blocks[5][8];
  for (auto &row : blocks) {
    for (int &block : row) {
      seed = seed * 1103515245 + 12345;
      block = 128 + (static_cast<int>((seed >> 16) % 200) - 100) * contrast / 100;
    }
  }
  av_frame_ptr frame{av_frame_alloc()};
  frame->format = AV_PIX_FMT_YUV420P;
  frame->width = width;
  frame->height = height;
  REQUIRE(av_frame_get_buffer(frame.get(), 32) == 0);
  for (int y = 0; y < height; y++) {
    for (int x = 0; x < width; x++) {
      const int column = (mirrored ? width - 1 - x : x) * 8 / width;
      frame->data[0][y * frame->linesize[0] + x] = blocks[y * 5 / height][column];
    }
  }
  memset(frame->data[1], 128, static_cast<size_t>(frame->linesize[1]) * (height / 2));
  memset(frame->data[2], 128, static_cast<size_t>(frame->linesize[2]) * (height / 2));
  return frame;
}

// Scene 1 with that many percent of its light, and scene 2 with the rest
av_frame_ptr PartOfScene1(int percent) {
  av_frame_ptr frame = Scene(640, 360, 1);
  const av_frame_ptr other = Scene(640, 360, 2);
  for (int i = 0; i < frame->linesize[0] * frame->height; i++)
    frame->data[0][i] = (frame->data[0][i] * percent + other->data[0][i] * (100 - percent)) / 100;
  return frame;
}

// A camera that sends its video with no protocol around it
CameraTestLink Raw(const TcpServer &server) {
  return {"tcp://127.0.0.1:" + std::to_string(server.Port()), "", ""};
}

}  // namespace

TEST_CASE("CameraTestCompare tells one view from another", "[camera_test]") {
  const av_frame_ptr scene = Scene(640, 360, 1);
  const av_frame_ptr black = Scene(640, 360, 1, false, 0);
  CHECK(CameraTestCompare(scene.get(), Scene(320, 240, 1).get()) == CameraTestView::Same);
  CHECK(CameraTestCompare(scene.get(), Scene(640, 360, 1, false, 50).get()) == CameraTestView::Same);
  CHECK(CameraTestCompare(scene.get(), Scene(640, 360, 1, true).get()) == CameraTestView::Different);
  CHECK(CameraTestCompare(scene.get(), Scene(640, 360, 2).get()) == CameraTestView::Different);
  // Two real cameras correlated up to 0.44, and a stream with its sides cut off
  // about 0.7 with the whole picture
  CHECK(CameraTestCompare(scene.get(), PartOfScene1(30).get()) == CameraTestView::Different);
  CHECK(CameraTestCompare(scene.get(), PartOfScene1(50).get()) == CameraTestView::Same);
  CHECK(CameraTestCompare(scene.get(), black.get()) == CameraTestView::Unclear);
  CHECK(CameraTestCompare(black.get(), scene.get()) == CameraTestView::Unclear);
}

TEST_CASE("CameraTestHoldOpen keeps streams open", "[camera_test]") {
  CameraTestLimits limits = Quick();
  limits.hold = 3s;

  SECTION("one") {
    EndlessCamera camera(Clip("sidx-moof.mp4").url);
    CameraTestHold held = CameraTestHoldOpen({Raw(camera)}, limits);
    CHECK(held.reason == "");
    CHECK(held.failed == -1);
    CHECK(held.key_frame_gap == 10);
  }
  SECTION("two of the same view") {
    EndlessCamera camera(Clip("sidx-moof.mp4").url);
    EndlessCamera small(Clip("sidx-moof.mp4").url);
    CameraTestHold held = CameraTestHoldOpen({Raw(camera), Raw(small)}, limits);
    CHECK(held.reason == "");
    CHECK(held.view == CameraTestView::Same);
    CHECK(camera.Connections() == 1);
    CHECK(small.Connections() == 1);
  }
}

TEST_CASE("CameraTestHoldOpen names the stream that failed", "[camera_test]") {
  EndlessCamera camera(Clip("sidx-moof.mp4").url);
  CameraTestLimits limits = Quick();
  limits.idle = 500ms;

  SECTION("it never answers") {
    SilentServer silent;
    CameraTestHold held = CameraTestHoldOpen({Raw(camera), Raw(silent)}, limits);
    CHECK(held.reason == "no_answer");
    CHECK(held.failed == 1);
  }
  SECTION("it stops") {
    EndlessCamera stops(Clip("sidx-moof.mp4").url);
    stops.burst_then_quiet = true;
    CameraTestHold held = CameraTestHoldOpen({Raw(camera), Raw(stops)}, limits);
    CHECK(held.reason == "no_answer");
    CHECK(held.failed == 1);
  }
  SECTION("it refuses a second viewer") {
    ScriptedServer full([](const std::string &) {
      return "HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\n\r\n";
    });
    CameraTestHold held = CameraTestHoldOpen({Raw(camera), {full.Url("http"), "", ""}}, limits);
    CHECK(held.reason == "camera_error");
    CHECK(held.failed == 1);
  }
}

namespace {

struct Ran {
  int status;
  nlohmann::json reply;
  std::string rest;  // what follows the first line
  std::string all;
};

Ran Run(const std::string &input) {
  std::istringstream in(input);
  std::ostringstream out;
  Ran ran = {};
  ran.status = CameraTestRun(in, out);
  ran.all = out.str();
  const size_t line = ran.all.find('\n');
  if (line != std::string::npos) {
    ran.reply = nlohmann::json::parse(ran.all.substr(0, line));
    ran.rest = ran.all.substr(line + 1);
  }
  return ran;
}

std::string Ask(const std::string &step, const std::vector<std::string> &urls) {
  return nlohmann::json{{"step", step}, {"urls", urls}, {"username", "admin"}, {"password", "p@ss\"w0rd"}}.dump();
}

}  // namespace

TEST_CASE("CameraTestRun opens a stream and sends its picture", "[camera_test]") {
  ScriptedServer camera([](const std::string &) { return Mp4Reply(); });
  const Ran ran = Run(Ask("open", {camera.Url("http")}));
  CHECK(ran.status == 0);
  CHECK(ran.reply["reason"] == "");
  CHECK(ran.reply["width"] == 160);
  CHECK(ran.reply["height"] == 120);
  CHECK(ran.reply["bits"] == 8);
  CHECK(ran.reply["codec"] == "h264");
  CHECK(ran.reply["audio"] == "aac");
  CHECK_THAT(ran.reply["fps"].get<double>(), WithinAbs(9.8, 0.5));
  CHECK(ran.rest.substr(0, 2) == "\xFF\xD8");
  CHECK(ran.reply["jpeg_bytes"] == ran.rest.size());
}

TEST_CASE("CameraTestRun reports a hold", "[camera_test]") {
  ScriptedServer camera([](const std::string &request) { return Rtsp(request, "404 Not Found"); });
  const Ran ran = Run(Ask("hold", {camera.Url("rtsp"), camera.Url("rtsp")}));
  CHECK(ran.status == 0);
  CHECK(ran.reply["reason"] == "not_found");
  CHECK(ran.reply["failed"].is_number_integer());
  CHECK(ran.reply["view"] == "unclear");
  CHECK(ran.reply["key_frame_gap"] == 0);
  CHECK(ran.rest == "");
}

TEST_CASE("CameraTestRun opens camera addresses only", "[camera_test]") {
  for (const char *url : {"file:///etc/passwd", "/etc/passwd", "tcp://127.0.0.1:1", "concat:/etc/passwd", "RTSPX://a", ""}) {
    INFO(url);
    const Ran ran = Run(Ask("open", {url}));
    CHECK(ran.status == 0);
    CHECK(ran.reply["reason"] == "address");
  }
  CHECK(Run(Ask("hold", {"rtsp://127.0.0.1:1/a", "file:///etc/passwd"})).reply["reason"] == "address");
}

TEST_CASE("CameraTestRun refuses input it cannot read", "[camera_test]") {
  for (const std::string &input : {std::string(), std::string("not json"), std::string("[]"), std::string("{}"),
                                   std::string(R"({"step":"open","urls":"rtsp://a"})"),
                                   std::string(R"({"step":"open","urls":[1]})"),
                                   std::string(R"({"step":"open","urls":["rtsp://a"],"password":5})"),
                                   Ask("open", {}), Ask("open", {"rtsp://a", "rtsp://b"}), Ask("hold", {}),
                                   Ask("hold", {"rtsp://a", "rtsp://b", "rtsp://c"}), Ask("other", {"rtsp://a"})}) {
    INFO(input);
    const Ran ran = Run(input);
    CHECK(ran.status == 1);
    CHECK(ran.all == "");
  }
}
