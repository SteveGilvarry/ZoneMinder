# ==========================================================================
#
# ZoneMinder ONVIF stream list
#
# This program is free software; you can redistribute it and/or
# modify it under the terms of the GNU General Public License
# as published by the Free Software Foundation; either version 2
# of the License, or (at your option) any later version.
#
# This program is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with this program; if not, write to the Free Software
# Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
#
# ==========================================================================
#
# Lists the streams of a camera that has not been added yet. It differs from
# ZoneMinder::ONVIF::profiles(), which the ONVIF probe page uses:
#
#  - A wrong password is tried once. Cameras lock an account after a few.
#  - The login carries the camera's own time. A login more than a few seconds
#    off is refused, and many cameras have the wrong time.
#  - Every request goes to the address given, whatever the camera says its own
#    address is.
#  - It says why there are no streams.
#
# The messages are built by hand, as in ZoneMinder::Control::ONVIF, because
# ONVIF::Client can do none of these.
#
package ZoneMinder::ONVIF::Streams;

use strict;
use warnings;

use Digest::SHA qw(sha1);
use HTTP::Request;
use LWP::UserAgent;
use MIME::Base64 qw(encode_base64);
use POSIX qw(strftime);
use Time::HiRes qw(time);
use Time::Local qw(timegm);
use URI;
use XML::LibXML;

use constant TIMEOUT => 5;
use constant MAX_REPLY => 1024 * 1024;

use constant DEVICE => 'http://www.onvif.org/ver10/device/wsdl';
use constant MEDIA => 'http://www.onvif.org/ver10/media/wsdl';
use constant SCHEMA => 'http://www.onvif.org/ver10/schema';
use constant WSS => 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-';

# Options: seconds, how long it may take, and source, to list the streams of
# that one only.
#
# Returns { reason, manufacturer, sources, streams }. reason is '' when there is a list,
# or one of:
#   no_answer  nothing at that address, or it stopped answering
#   not_found  it answered, but not as an ONVIF camera does
#   login      it refused the login
# Each stream is { url, source, name, width, height }. source is the number of
# the lens or recorder channel, in the order the camera lists them, or undef if
# the camera does not say. sources is how many there are. The size is what the
# camera claims, 0 if it does not say.
#
# A recorder needs a request for each stream. When the time is up the list holds
# what there was time for, and the small stream of each source comes first.
sub list {
  my ($url, $username, $password, %options) = @_;
  my $self = {
    username => $username // '',
    password => $password // '',
    offset => 0,
    end => time() + ($options{seconds} // 60),
    source => $options{source},
    ua => LWP::UserAgent->new(
      timeout => TIMEOUT,
      max_size => MAX_REPLY,
      requests_redirectable => [],
      # Cameras sign their own certificates
      ssl_opts => { verify_hostname => 0, SSL_verify_mode => 0 },
    ),
  };
  my $result = { reason => '', manufacturer => '', sources => 0, streams => [] };

  my ($reason, $reply) = _call($self, $url, '<GetSystemDateAndTime xmlns="'.DEVICE.'"/>');
  # Any SOAP reply shows that this is a camera. Some want a login even for the time.
  if ($reason eq 'no_answer' or $reason eq 'not_found') {
    $$result{reason} = $reason;
    return $result;
  }
  $$self{offset} = _clock_offset($reply) if !$reason;

  # The first request with a login. It needs one on every camera, so that a
  # wrong password is found out here and is not tried again.
  $$self{login} = 1;
  ($reason, $reply) = _call($self, $url, '<GetDeviceInformation xmlns="'.DEVICE.'"/>');
  $$result{manufacturer} = _text($reply, 'Manufacturer') if !$reason;

  # A fault may only mean that it does not have this request
  if (!$reason or $reason eq 'fault') {
    ($reason, $reply) = _call($self, $url, '<GetCapabilities xmlns="'.DEVICE.'"><Category>Media</Category></GetCapabilities>');
    my $media = $reason ? '' : _text($reply, 'Media', 'XAddr');
    if (!$reason) {
      $reason = $media ? '' : 'not_found';
      ($reason, @$result{'streams', 'sources'}) = _streams($self, _at_host($media, $url)) if $media;
    }
  }
  $$result{reason} = $reason eq 'fault' ? 'not_found' : $reason;
  return $result;
}

sub _streams {
  my ($self, $media) = @_;
  my ($reason, $reply) = _call($self, $media, '<GetProfiles xmlns="'.MEDIA.'"/>');
  return ($reason, [], 0) if $reason;

  my (@streams, %number, %smallest);
  foreach my $profile (_nodes($reply, 'Profiles')) {
    my $token = _text($profile, 'VideoSourceConfiguration', 'SourceToken');
    my $known = keys %number;
    $number{$token} //= $known + 1 if $token ne '';
    # A main stream in a codec this version of ONVIF does not know has no
    # VideoEncoderConfiguration, but it is there to be opened.
    push @streams, {
      token => $profile->getAttribute('token') // '',
      source => $number{$token},
      name => _text($profile, 'Name'),
      width => _number(_text($profile, 'VideoEncoderConfiguration', 'Resolution', 'Width')),
      height => _number(_text($profile, 'VideoEncoderConfiguration', 'Resolution', 'Height')),
    };
  }
  if ($$self{source}) {
    @streams = grep { !defined $$_{source} or $$_{source} == $$self{source} } @streams;
  }

  my $size = sub { my $stream = shift; return $$stream{width} * $$stream{height} || 9e9 };
  foreach my $stream (@streams) {
    my $source = $$stream{source} // '';
    $smallest{$source} = $stream if !$smallest{$source} or $size->($stream) < $size->($smallest{$source});
  }
  my @first = grep { $smallest{$$_{source} // ''} == $_ } @streams;
  my @then = grep { $smallest{$$_{source} // ''} != $_ } @streams;
  foreach my $stream (@first, @then) {
    # The ONVIF documents spell it both ways
    foreach my $type ('RTP-Unicast', 'RTP_unicast') {
      ($reason, my $answer) = _call($self, $media, '<GetStreamUri xmlns="'.MEDIA.'"><StreamSetup>'
        .'<Stream xmlns="'.SCHEMA.'">'.$type.'</Stream>'
        .'<Transport xmlns="'.SCHEMA.'"><Protocol>RTSP</Protocol></Transport>'
        .'</StreamSetup><ProfileToken>'._escape($$stream{token}).'</ProfileToken></GetStreamUri>');
      last if $reason eq 'no_answer';
      $$stream{url} = $reason ? '' : _text($answer, 'MediaUri', 'Uri');
      last if $$stream{url} ne '';
    }
    last if $reason eq 'no_answer';
  }
  @streams = grep { ($$_{url} // '') ne '' } @streams;
  foreach my $stream (@streams) {
    delete $$stream{token};
    # Use as a hash key can make it text, and JSON shows the difference
    $$stream{source} += 0 if defined $$stream{source};
  }
  return (($reason eq 'no_answer' and !@streams) ? $reason : '', \@streams, scalar keys %number);
}

# Sends one request. Returns a reason and the reply's Body. The reason is '',
# no_answer, not_found, login, or fault for any other refusal.
sub _call {
  my ($self, $url, $body) = @_;
  my $request = HTTP::Request->new(POST => $url);
  $request->header('Content-Type' => 'application/soap+xml; charset=utf-8');
  my $message = '<?xml version="1.0" encoding="UTF-8"?><s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope">'
    .($$self{login} ? _login($self) : '').'<s:Body>'.$body.'</s:Body></s:Envelope>';
  utf8::encode($message) if utf8::is_utf8($message);
  $request->content($message);

  my $left = $$self{end} - time();
  return ('no_answer') if $left <= 0;
  $$self{ua}->timeout($left < TIMEOUT ? $left : TIMEOUT);
  my $response = $$self{ua}->request($request);
  # LWP makes up a reply itself when it could not connect or gave up waiting
  return ('no_answer') if ($response->header('Client-Warning') // '') eq 'Internal response';
  return ('login') if $response->code() == 401 or ($$self{login} and $response->code() == 403);

  my $document = eval {
    XML::LibXML->new(no_network => 1, load_ext_dtd => 0, expand_entities => 0, huge => 0)
      ->parse_string($response->decoded_content(charset => 'none') // '');
  };
  my ($envelope) = $document ? _nodes($document, 'Body') : ();
  return ('not_found') if !$envelope;
  my ($fault) = _nodes($envelope, 'Fault');
  return ('', $envelope) if !$fault;
  return ($fault->textContent() =~ /NotAuthorized|FailedAuthentication|FailedCheck|InvalidSecurity|not authorized/i ? 'login' : 'fault');
}

sub _login {
  my $self = shift;
  return '' if $$self{username} eq '';
  my ($username, $password) = @$self{'username', 'password'};
  utf8::encode($password) if utf8::is_utf8($password);
  my $nonce = join('', map { chr(int(rand(256))) } 1 .. 16);
  my $created = strftime('%Y-%m-%dT%H:%M:%SZ', gmtime(time() + $$self{offset}));
  return '<s:Header><Security s:mustUnderstand="1" xmlns="'.WSS.'wssecurity-secext-1.0.xsd"><UsernameToken>'
    .'<Username>'._escape($username).'</Username>'
    .'<Password Type="'.WSS.'username-token-profile-1.0#PasswordDigest">'.encode_base64(sha1($nonce.$created.$password), '').'</Password>'
    .'<Nonce EncodingType="'.WSS.'soap-message-security-1.0#Base64Binary">'.encode_base64($nonce, '').'</Nonce>'
    .'<Created xmlns="'.WSS.'wssecurity-utility-1.0.xsd">'.$created.'</Created>'
    .'</UsernameToken></Security></s:Header>';
}

# How far the camera's clock is ahead of ours, in seconds
sub _clock_offset {
  my $reply = shift;
  my ($utc) = _nodes($reply, 'UTCDateTime');
  return 0 if !$utc;
  my @parts = map { _text($utc, $_) } qw(Second Minute Hour Day Month Year);
  return 0 if grep { !/^\d+$/ } @parts;
  $parts[4]--;
  my $time = eval { timegm(@parts) };
  return defined $time ? $time - time() : 0;
}

# $address with the host it was reached at. A camera behind a router gives the
# address it has there, and the login must not go to a host nobody typed.
sub _at_host {
  my ($address, $reached) = @_;
  my $uri = URI->new($address);
  my $at = URI->new($reached);
  return $reached if !$uri->can('host');
  return $address if lc($uri->host() // '') eq lc($at->host());
  $uri->scheme($at->scheme());
  $uri->host($at->host());
  $uri->port($at->port());
  return $uri->as_string();
}

# Elements by name, whatever prefix the camera uses
sub _nodes {
  my ($node, $name) = @_;
  return $node->findnodes('.//*[local-name()="'.$name.'"]');
}

# The text at a path of element names, or ''
sub _text {
  my ($node, @path) = @_;
  my $path = shift(@path);
  my ($found) = $node->findnodes('.//*[local-name()="'.$path.'"]'.join('', map { '/*[local-name()="'.$_.'"]' } @path));
  my $text = $found ? $found->textContent() : '';
  $text =~ s/^\s+|\s+$//g;
  return $text;
}

sub _number {
  my $text = shift;
  return $text =~ /^\d{1,5}$/ ? int($text) : 0;
}

sub _escape {
  my $text = shift;
  my %entity = ('&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&apos;');
  $text =~ s/([&<>"'])/$entity{$1}/g;
  return $text;
}

1;
__END__

=head1 NAME

ZoneMinder::ONVIF::Streams - list the streams of a camera before it is added

=head1 SYNOPSIS

  use ZoneMinder::ONVIF::Streams;
  my $found = ZoneMinder::ONVIF::Streams::list('http://192.168.1.20/onvif/device_service', 'admin', 'secret');
  print $$found{reason} || map { "$$_{url}\n" } @{$$found{streams}};

=head1 COPYRIGHT AND LICENSE

Copyright (C) 2026  ZoneMinder Inc

This library is free software; you can redistribute it and/or modify
it under the same terms as Perl itself, either Perl version 5.8.3 or,
at your option, any later version of Perl 5 you may have available.

=cut
