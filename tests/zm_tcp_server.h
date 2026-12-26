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
#include <atomic>
#include <chrono>
#include <netinet/in.h>
#include <poll.h>
#include <sys/socket.h>
#include <thread>
#include <unistd.h>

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

#endif  // ZM_TCP_SERVER_H
