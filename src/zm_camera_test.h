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

#ifndef ZM_CAMERA_TEST_H
#define ZM_CAMERA_TEST_H

#include "zm_ffmpeg.h"

#include <chrono>
#include <iosfwd>
#include <string>
#include <vector>

// Opens a camera's stream without a monitor, to find out what it sends before
// the camera is added. "zmc --test" runs these.
//
// The login is kept apart from the URL, and is never logged.

struct CameraTestLink {
  std::string url;
  std::string username;
  std::string password;
};

struct CameraTestLimits {
  std::chrono::milliseconds connect{10000};
  std::chrono::milliseconds picture{20000};  // counted from the start, connecting included
  std::chrono::milliseconds measure{3000};
  std::chrono::milliseconds hold{10000};     // counted from when every stream has started
  std::chrono::milliseconds idle{5000};      // the longest wait for a packet while holding
};

struct CameraTestStream {
  // "" when a picture arrived. Otherwise login, not_found, no_answer,
  // camera_error, no_picture or unsupported.
  std::string reason;
  int width = 0;   // of the decoded picture
  int height = 0;
  int bits = 0;    // per sample
  double fps = 0;
  std::string codec;
  std::string audio;  // "" without sound
  std::string jpeg;   // the first picture
};

// What an error from opening a stream means to the person adding the camera
std::string CameraTestReason(int averror);

// The picture as a JPEG, its long side at most 960
std::string CameraTestJpeg(const AVFrame *frame);

CameraTestStream CameraTestOpen(const CameraTestLink &link, const CameraTestLimits &limits);

enum class CameraTestView { Same, Different, Unclear };

// Whether two pictures, of any size, show the same view. Unclear when either
// is too even to tell, as at night.
CameraTestView CameraTestCompare(const AVFrame *a, const AVFrame *b);

struct CameraTestHold {
  std::string reason;  // "" when every stream kept coming
  int failed = -1;     // which link did not
  CameraTestView view = CameraTestView::Unclear;  // of the first two links
  // The most frames from one key frame to the next, in the first link. Where
  // the next one had not come by the end, the frames so far count.
  int key_frame_gap = 0;
};

// Opens all the links at once, as capture will, and keeps them open
CameraTestHold CameraTestHoldOpen(const std::vector<CameraTestLink> &links, const CameraTestLimits &limits);

// What "zmc --test" does. Reads one JSON object from in:
//   {"step": "open" or "hold", "urls": [...], "username": "", "password": ""}
// open takes one URL and hold takes one or two. Writes the result to out as
// one line of JSON, and after it, for open, jpeg_bytes bytes of JPEG.
// Returns the exit status: 0, or 1 with nothing written if it cannot read in.
int CameraTestRun(std::istream &in, std::ostream &out);

#endif  // ZM_CAMERA_TEST_H
