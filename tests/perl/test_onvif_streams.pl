#!/usr/bin/perl
#
# "zmonvif-probe.pl streams" lists a camera's streams before it is added.
# It runs here against a small ONVIF camera that checks the login as a real
# one does, by its own clock.
#
# Run as: perl tests/perl/test_onvif_streams.pl
#
use strict;
use warnings;
use FindBin;
use Digest::SHA qw(sha1);
use File::Path qw(make_path);
use File::Temp qw(tempdir);
use IO::Socket::INET;
use MIME::Base64;
use POSIX qw(strftime);
use Time::Local qw(timegm);

my $root = $ENV{ZM_TEST_ROOT} // "$FindBin::Bin/../..";
use JSON::MaybeXS qw(encode_json decode_json);

my ($failures, $passes) = (0, 0);
sub check {
  my ($name, $got, $want) = @_;
  if (($got // '(undef)') eq ($want // '(undef)')) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n  got:  ".($got // '(undef)')."\n  want: ".($want // '(undef)')."\n";
  }
}

my $dir = tempdir(CLEANUP => 1);
my $script = "$dir/zmonvif-probe.pl";
{
  open(my $in, '<', "$root/scripts/zmonvif-probe.pl.in") or die "Can't read zmonvif-probe.pl.in: $!";
  my $source = do { local $/; <$in> };
  $source =~ s/\@PERL_EXECUTABLE\@/$^X/g;
  $source =~ s/\@EXTRA_PERL_LIB\@//g;
  open(my $out, '>', $script) or die "Can't write $script: $!";
  print $out $source;
  # What the other commands use is not wanted here, and may not be installed
  make_path("$dir/stubs/ONVIF", "$dir/stubs/ZoneMinder");
  for my $stub (['ONVIF/Client.pm', 'ONVIF::Client'], ['ZoneMinder/ONVIF.pm', 'ZoneMinder::ONVIF']) {
    open(my $fh, '>', "$dir/stubs/$$stub[0]") or die "Can't write a stub: $!";
    print $fh "package $$stub[1]; our \$verbose; 1;\n";
  }
}

my ($USER, $PASS) = ("ad'min", q{p<&"'>: %s});

sub envelope { return '<?xml version="1.0"?><s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope" xmlns:tt="http://www.onvif.org/ver10/schema"><s:Body>'.shift().'</s:Body></s:Envelope>' }
sub fault { return envelope('<s:Fault><s:Code><s:Value>s:Sender</s:Value><s:Subcode><s:Value>ter:'.shift().'</s:Value></s:Subcode></s:Code><s:Reason><s:Text xml:lang="en">'.shift().'</s:Text></s:Reason></s:Fault>') }
sub text {
  my ($xml, $tag) = @_;
  my ($text) = $xml =~ m{<(?:\w+:)?$tag\b[^>]*>([^<]*)<};
  $text //= '';
  $text =~ s/&lt;/</g; $text =~ s/&gt;/>/g; $text =~ s/&quot;/"/g; $text =~ s/&apos;/'/g; $text =~ s/&amp;/&/g;
  return $text;
}
sub profile {
  my ($token, $source, $width, $height) = @_;
  return "<trt:Profiles token=\"$token\"><tt:Name>Name &amp; $token</tt:Name>"
    ."<tt:VideoSourceConfiguration token=\"c\"><tt:Name>v</tt:Name><tt:SourceToken>$source</tt:SourceToken></tt:VideoSourceConfiguration>"
    .($width ? "<tt:VideoEncoderConfiguration token=\"e\"><tt:Encoding>H264</tt:Encoding><tt:Resolution><tt:Width>$width</tt:Width><tt:Height>$height</tt:Height></tt:Resolution></tt:VideoEncoderConfiguration>" : '')
    .'</trt:Profiles>';
}

# Answers one request. %camera: clock (seconds from ours), media (its address
# for the media service), no_clock, http_401, raw (sends this for everything)
sub answer {
  my ($camera, $request, $body, $port) = @_;
  return (200, $$camera{raw}) if defined $$camera{raw};
  return (403, '<html>Forbidden</html>') if $$camera{http_403} and $body =~ /UsernameToken/;
  return (200, '<html>What?</html>') if $$camera{not_soap} and $body =~ /UsernameToken/;
  my $clock = time() + ($$camera{clock} // 0);
  if ($body =~ /GetSystemDateAndTime/) {
    return (400, fault('NotAuthorized', 'no')) if $$camera{no_clock};
    my @t = gmtime($clock);
    return (200, envelope('<tds:GetSystemDateAndTimeResponse xmlns:tds="d"><tds:SystemDateAndTime><tt:DateTimeType>NTP</tt:DateTimeType>'
      .'<tt:UTCDateTime><tt:Time><tt:Hour>'.$t[2].'</tt:Hour><tt:Minute>'.$t[1].'</tt:Minute><tt:Second>'.$t[0].'</tt:Second></tt:Time>'
      .'<tt:Date><tt:Year>'.($t[5]+1900).'</tt:Year><tt:Month>'.($t[4]+1).'</tt:Month><tt:Day>'.$t[3].'</tt:Day></tt:Date></tt:UTCDateTime>'
      .'</tds:SystemDateAndTime></tds:GetSystemDateAndTimeResponse>'));
  }

  my $created = text($body, 'Created');
  my $right = 0;
  if ($created =~ /^(\d+)-(\d+)-(\d+)T(\d+):(\d+):(\d+)Z$/) {
    my $digest = encode_base64(sha1(decode_base64(text($body, 'Nonce')).$created.$PASS), '');
    $right = (text($body, 'Username') eq $USER and text($body, 'Password') eq $digest
      and abs(timegm($6, $5, $4, $3, $2 - 1, $1) - $clock) <= 5);
  }
  if (!$right) {
    return (401, '') if $$camera{http_401};
    return (400, fault('NotAuthorized', 'Sender not authorized'));
  }
  return (200, envelope('<tds:GetDeviceInformationResponse xmlns:tds="d"><tds:Manufacturer>HIKVISION</tds:Manufacturer></tds:GetDeviceInformationResponse>'))
    if $body =~ /GetDeviceInformation/;
  return (200, envelope('<tds:GetCapabilitiesResponse xmlns:tds="d"><tds:Capabilities><tt:Media><tt:XAddr>'
    .($$camera{media} // "http://127.0.0.1:$port/onvif/Media").'</tt:XAddr></tt:Media></tds:Capabilities></tds:GetCapabilitiesResponse>'))
    if $body =~ /GetCapabilities/;
  return (404, 'nothing here') if $request !~ m{^POST /onvif/Media };
  return (200, envelope('<trt:GetProfilesResponse xmlns:trt="m">'.join('', @{$$camera{profiles}}).'</trt:GetProfilesResponse>'))
    if $$camera{profiles} and $body =~ /GetProfiles/;
  select(undef, undef, undef, $$camera{slow}) if $$camera{slow} and $body =~ /GetStreamUri/;
  return (200, envelope('<trt:GetProfilesResponse xmlns:trt="m">'.profile('P1', 'VS1', 3840, 2160).profile('P2', 'VS1', 640, 360)
    .profile('P3', 'VS2', 0, 0).profile('P4', 'VS2', 320, 240).'</trt:GetProfilesResponse>')) if $body =~ /GetProfiles/;
  if ($body =~ /GetStreamUri/) {
    my $token = text($body, 'ProfileToken');
    return (400, fault('InvalidStreamSetup', 'no')) if $token eq 'P4';  # no address for this one
    return (400, fault('InvalidArgVal', 'no')) if $token eq 'P2' and text($body, 'Stream') ne 'RTP_unicast';
    return (200, envelope("<trt:GetStreamUriResponse xmlns:trt=\"m\"><trt:MediaUri><tt:Uri>rtsp://192.168.0.64:554/$token?a=1&amp;b=2</tt:Uri></trt:MediaUri></trt:GetStreamUriResponse>"));
  }
  return (400, fault('ActionNotSupported', 'no'));
}

# Runs the command against a camera. Returns the reply, the requests and
# everything it printed.
sub run {
  my ($camera, $username, $password, %more) = @_;
  my $listener = IO::Socket::INET->new(Listen => 5, LocalAddr => '127.0.0.1', Proto => 'tcp') or die "listen: $!";
  my $port = $listener->sockport();
  my $log = "$dir/requests";
  unlink $log;
  my $pid = fork();
  if (!$pid) {
    while (my $client = $listener->accept()) {
      my ($head, $length) = ('', 0);
      while (my $line = <$client>) {
        $head .= $line;
        $length = $1 if $line =~ /^Content-Length:\s*(\d+)/i;
        last if $line =~ /^\r?\n$/;
      }
      my $body = '';
      read($client, $body, $length) if $length;
      open(my $fh, '>>', $log);
      print $fh encode_json({ head => $head, body => $body })."\n";
      close($fh);
      my ($status, $reply) = answer($camera, $head, $body, $port);
      print $client "HTTP/1.1 $status X\r\nContent-Type: application/soap+xml\r\nContent-Length: ".length($reply)."\r\nConnection: close\r\n\r\n$reply";
      close($client);
    }
    POSIX::_exit(0);
  }
  close($listener);
  open(my $in, '>', "$dir/stdin");
  print $in encode_json({ username => $username, password => $password, %more });
  close($in);
  my $out = qx($^X -I$dir/stubs -I$root/scripts/ZoneMinder/lib $script streams http://127.0.0.1:$port/onvif/device_service < $dir/stdin 2>$dir/stderr);
  kill('KILL', $pid);
  waitpid($pid, 0);
  my @requests;
  if (open(my $fh, '<', $log)) { @requests = map { decode_json($_) } <$fh> }
  my $errors = do { open(my $fh, '<', "$dir/stderr"); local $/; <$fh> // '' };
  my $reply = eval { decode_json($out) };
  return { reply => $reply // {}, requests => \@requests, output => $out.$errors, port => $port };
}
sub logins { return scalar grep { $$_{body} =~ /UsernameToken/ } @{$_[0]{requests}} }

my $ran = run({}, $USER, $PASS);
my @streams = @{$$ran{reply}{streams} // []};
check('it works', $$ran{reply}{reason}, '');
check('the manufacturer', $$ran{reply}{manufacturer}, 'HIKVISION');
check('streams in the order of the camera, without the one that has no address',
  join(' ', map { "$$_{source}:$$_{width}x$$_{height}" } @streams), '1:3840x2160 1:640x360 2:0x0');
check('how many cameras', $$ran{reply}{sources}, 2);
check('a source is a number in the JSON, not text', scalar(() = $$ran{output} =~ /"source":\d/g), 3);
check('the address, decoded', $streams[0]{url}, 'rtsp://192.168.0.64:554/P1?a=1&b=2');
check('the name, decoded', $streams[0]{name}, 'Name & P1');
check('an address asked for in the old spelling', $streams[1]{url}, 'rtsp://192.168.0.64:554/P2?a=1&b=2');
check('one line of output', scalar(() = $$ran{output} =~ /\n/g), 1);
check('the first request carries no login', $$ran{requests}[0]{body} =~ /Username/ ? 'login' : 'none', 'none');
check('the password is not sent as text', (grep { index($$_{body}, 'p&lt;') >= 0 or index($$_{body}, 'p<') >= 0 } @{$$ran{requests}}) ? 'sent' : 'not', 'not');

$ran = run({ clock => -5 * 3600 }, $USER, $PASS);
check('a camera 5 hours behind', $$ran{reply}{reason}.' '.@{$$ran{reply}{streams} // []}, ' 3');
$ran = run({ clock => 400 * 86400 }, $USER, $PASS);
check('a camera over a year ahead', $$ran{reply}{reason}.' '.@{$$ran{reply}{streams} // []}, ' 3');
$ran = run({ no_clock => 1 }, $USER, $PASS);
check('a camera that will not give its time', $$ran{reply}{reason}.' '.@{$$ran{reply}{streams} // []}, ' 3');

for my $http_401 (0, 1) {
  $ran = run({ http_401 => $http_401 }, $USER, 'wrong-Pa55');
  my $how = $http_401 ? 'HTTP 401' : 'a SOAP fault';
  check("a wrong password, refused by $how", $$ran{reply}{reason}, 'login');
  check("it is tried once, refused by $how", logins($ran), 1);
  check("and it is not printed, refused by $how", index($$ran{output}, 'wrong-Pa55'), -1);
}
$ran = run({ http_403 => 1 }, $USER, 'wrong-Pa55');
check('a wrong password, refused by a bare HTTP 403', $$ran{reply}{reason}.' '.logins($ran), 'login 1');
$ran = run({ not_soap => 1 }, $USER, $PASS);
check('no second login after a reply that is not ONVIF', $$ran{reply}{reason}.' '.logins($ran), 'not_found 1');

$ran = run({}, '', '');
check('no login given', $$ran{reply}{reason}, 'login');

$ran = run({ media => 'http://10.255.255.1:8000/onvif/Media' }, $USER, $PASS);
check('a media service at another address is asked at the one given', $$ran{reply}{reason}.' '.@{$$ran{reply}{streams} // []}, ' 3');

$ran = run({ raw => '<html>Router login</html>' }, $USER, $PASS);
check('something that is not ONVIF', $$ran{reply}{reason}, 'not_found');
check('gets no login', logins($ran), 0);
$ran = run({ raw => '' }, $USER, $PASS);
check('an empty reply', $$ran{reply}{reason}, 'not_found');

# A profile that names no source is not another camera
sub sources { return join(' ', map { ($$_{source} // 'none').':'.$$_{width} } @{$_[0]{reply}{streams} // []}) }
(my $nameless = profile('P5', '', 640, 480)) =~ s{<tt:VideoSourceConfiguration.*?</tt:VideoSourceConfiguration>}{};
$ran = run({ profiles => [profile('P1', 'VS1', 1920, 1080), $nameless] }, $USER, $PASS);
check('a profile without a source', sources($ran).' of '.($$ran{reply}{sources} // ''), '1:1920 none:640 of 1');

# A recorder: 8 cameras of two streams, large first, and 0.2 s for each address
my @recorder = map { (profile("L$_", "VS$_", 3840, 2160), profile("S$_", "VS$_", 640, 360)) } 1 .. 8;
$ran = run({ profiles => \@recorder, slow => 0.2 }, $USER, $PASS, seconds => 2.5);
check('out of time: the small stream of every camera, in order',
  sources($ran) =~ /^(?:\d:3840 )?1:640 (?:\d:3840 )?2:640 (?:\d:3840 )?3:640 (?:\d:3840 )?4:640 (?:\d:3840 )?5:640 (?:\d:3840 )?6:640 (?:\d:3840 )?7:640 (?:\d:3840 )?8:640$/ ? 'yes' : sources($ran), 'yes');
check('and no failure', $$ran{reply}{reason}.$$ran{reply}{sources}, '8');
$ran = run({ profiles => \@recorder }, $USER, $PASS, source => 7);
check('only the camera that was picked', sources($ran).' of '.($$ran{reply}{sources} // ''), '7:3840 7:640 of 8');
check('without asking for the others', scalar(grep { $$_{body} =~ /GetStreamUri/ } @{$$ran{requests}}), 2);

{
  my $free = IO::Socket::INET->new(Listen => 1, LocalAddr => '127.0.0.1');
  my $port = $free->sockport();
  close($free);
  my $out = qx(echo '{}' | $^X -I$dir/stubs -I$root/scripts/ZoneMinder/lib $script streams http://127.0.0.1:$port/onvif/device_service 2>&1);
  check('nothing there', scalar(eval { decode_json($out)->{reason} }), 'no_answer');
  $out = qx(echo 'nonsense' | $^X -I$dir/stubs -I$root/scripts/ZoneMinder/lib $script streams http://127.0.0.1:$port/x 2>&1);
  check('input it cannot read', ($? >> 8).($out =~ /nonsense/ ? ' quoted' : ''), '1');
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
