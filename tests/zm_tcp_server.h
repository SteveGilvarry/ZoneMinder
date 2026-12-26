/*
 * This file is part of the ZoneMinder Project. See AUTHORS file for Copyright information
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the
 * Free Software Foundation; either version 2 of the License, or (at your
 * option) any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program. If not, see <http://www.gnu.org/licenses/>.
 */

#ifndef ZM_TCP_SERVER_H
#define ZM_TCP_SERVER_H

#include "zm_catch2.h"

#include <arpa/inet.h>
#include <algorithm>
#include <atomic>
#include <chrono>
#include <fstream>
#include <iterator>
#include <mutex>
#include <netinet/in.h>
#include <poll.h>
#include <string>
#include <sys/socket.h>
#include <thread>
#include <unistd.h>
#include <vector>

// A TCP port on the loopback. What it does with a connection is up to serve.
class TcpServer {
 public:
  TcpServer() {
    fd_ = ::socket(AF_INET, SOCK_STREAM, 0);
    REQUIRE(fd_ >= 0);
    sockaddr_in addr = {};
    addr.sin_family = AF_INET;
    addr.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    REQUIRE(::bind(fd_, reinterpret_cast<sockaddr *>(&addr), sizeof(addr)) == 0);
    REQUIRE(::listen(fd_, 4) == 0);
    socklen_t len = sizeof(addr);
    REQUIRE(::getsockname(fd_, reinterpret_cast<sockaddr *>(&addr), &len) == 0);
    port_ = ntohs(addr.sin_port);
  }
  virtual ~TcpServer() { Shutdown(); }

  int Port() const { return port_; }

 protected:
  void Run() { thread_ = std::thread([this] { Accept(); }); }
  void Shutdown() {
    stop_ = true;
    if (fd_ >= 0)
      ::shutdown(fd_, SHUT_RDWR);
    if (thread_.joinable())
      thread_.join();
    if (fd_ >= 0)
      ::close(fd_);
    fd_ = -1;
  }
  virtual void Serve(int client) = 0;

  std::atomic<bool> stop_{false};

 private:
  void Accept() {
    while (!stop_) {
      // shutdown() on a listening socket wakes accept() on Linux but not on
      // every macOS, so wait with a timeout and look at stop_
      pollfd waiting = {fd_, POLLIN, 0};
      if (::poll(&waiting, 1, 50) <= 0)
        continue;
      int client = ::accept(fd_, nullptr, nullptr);
      if (client < 0)
        return;
      Serve(client);
      ::close(client);
    }
  }

  int fd_ = -1;
  int port_ = 0;
  std::thread thread_;
};

// Accepts and never answers, so an RTSP open against it blocks until it is
// interrupted.
class SilentServer : public TcpServer {
 public:
  SilentServer() { Run(); }
  ~SilentServer() override { Shutdown(); }

 protected:
  void Serve(int client) override {
    char byte;
    while (!stop_ and ::recv(client, &byte, 1, MSG_DONTWAIT) != 0)
      std::this_thread::sleep_for(std::chrono::milliseconds(10));
  }
};

// A camera that never stops: sends a fragmented mp4's header once, then its
// fragments over and over at about the rate they play. The timestamps start
// again on each pass, which a consumer sees as a stream that keeps coming.
class EndlessCamera : public TcpServer {
 public:
  explicit EndlessCamera(const std::string &path) {
    std::ifstream file(path, std::ios::binary);
    data_.assign(std::istreambuf_iterator<char>(file), std::istreambuf_iterator<char>());
    // Top-level boxes: u32 big-endian size, then a four character type
    size_t pos = 0;
    fragments_end_ = data_.size();
    while (pos + 8 <= data_.size()) {
      const unsigned char *box = reinterpret_cast<const unsigned char *>(data_.data()) + pos;
      size_t size = (size_t{box[0]} << 24) | (size_t{box[1]} << 16) | (size_t{box[2]} << 8) | box[3];
      std::string type(data_.data() + pos + 4, 4);
      if (type == "moof" and fragments_begin_ == 0)
        fragments_begin_ = pos;
      if (type == "mfra")
        fragments_end_ = pos;
      if (size < 8)
        break;
      pos += size;
    }
    REQUIRE(fragments_begin_ > 0);
    REQUIRE(fragments_end_ > fragments_begin_);
    Run();
  }
  ~EndlessCamera() override { Shutdown(); }

  int Connections() const { return connections_; }
  bool PeerGone() const { return peer_gone_; }
  // When each connection was accepted
  std::vector<std::chrono::steady_clock::time_point> ConnectedAt() const {
    std::lock_guard<std::mutex> lock(mutex_);
    return connected_at_;
  }

  // Set to stop sending and keep the connection, as a camera that hangs does
  std::atomic<bool> quiet{false};
  // Set before a connection to send the whole file at once and then go quiet
  std::atomic<bool> burst_then_quiet{false};

 protected:
  void Serve(int client) override {
    ++connections_;
    {
      std::lock_guard<std::mutex> lock(mutex_);
      connected_at_.push_back(std::chrono::steady_clock::now());
    }
    peer_gone_ = false;
    if (burst_then_quiet) {
      if (Send(client, 0, fragments_end_))
        Hold(client);
      return;
    }
    if (!Send(client, 0, fragments_begin_))
      return;
    while (!stop_) {
      for (size_t pos = fragments_begin_; pos < fragments_end_ and !stop_; pos += kStep) {
        if (quiet) {
          Hold(client);
          return;
        }
        if (!Send(client, pos, std::min(pos + kStep, fragments_end_)))
          return;
        std::this_thread::sleep_for(std::chrono::milliseconds(50));
      }
    }
  }

 private:
  // Sends nothing more, until the peer closes the connection
  void Hold(int client) {
    char byte;
    while (!stop_) {
      if (::recv(client, &byte, 1, MSG_DONTWAIT) == 0) {
        peer_gone_ = true;
        return;
      }
      std::this_thread::sleep_for(std::chrono::milliseconds(10));
    }
  }

  bool Send(int client, size_t begin, size_t end) {
    if (::send(client, data_.data() + begin, end - begin, MSG_NOSIGNAL)
        == static_cast<ssize_t>(end - begin))
      return true;
    peer_gone_ = true;
    return false;
  }

  static constexpr size_t kStep = 1200;

  std::vector<char> data_;
  size_t fragments_begin_ = 0;
  size_t fragments_end_ = 0;
  std::atomic<int> connections_{0};
  std::atomic<bool> peer_gone_{false};
  mutable std::mutex mutex_;
  std::vector<std::chrono::steady_clock::time_point> connected_at_;
};

#endif  // ZM_TCP_SERVER_H
