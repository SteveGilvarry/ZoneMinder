#!/usr/bin/perl
#
# An email that the mail server does not take has to count as failed. Without
# ZM_NEW_MAIL_MODULES it counted as sent, because smtpsend returns nothing
# then instead of dying. The test email of the Options page asks the same sub.
#
# Run as: perl tests/perl/test_zmfilter_email_refused.pl
#
use strict;
use warnings;
use FindBin;

our %Config = (ZM_FROM_EMAIL => 'zm@example.com', ZM_EMAIL_HOST => 'mail.example.com', ZM_NEW_MAIL_MODULES => 0);
our (@errors, @accepted, %sent);
sub Debug {} sub Info {} sub Warning {} sub Error { push @errors, @_ }

package MIME::Entity;
sub build { my ($class, %args) = @_; %main::sent = %args; return bless {}, $class; }
sub attach {}
sub smtpsend { my ($self, %args) = @_; $main::sent{Host} = $args{Host}; return @main::accepted; }
package main;
$INC{'MIME/Entity.pm'} = 1;

my $file = $ENV{ZMFILTER_IN} || "$FindBin::Bin/../../scripts/zmfilter.pl.in";
open(my $fh, '<', $file) or die "Can't read $file: $!";
my $src = do { local $/; <$fh> };
close($fh);
foreach my $name (qw(smtpSend sendTheEmail sendTestEmail)) {
  my ($sub) = $src =~ /^(sub $name \{.*?^\}[^\n]*\n)/ms;
  die "$name not found\n" if !$sub;
  eval "$sub; 1" or die "Can't compile $name: $@";
}

my $failures = 0;
sub check {
  my ($name, $ok) = @_;
  print(($ok ? 'ok' : 'FAIL')." - $name\n");
  $failures++ if !$ok;
}

@accepted = ('you@example.com');
check('an email that was taken is sent', sendTheEmail({EmailTo => 'you@example.com'}, 'subject', 'body') == 1);
check('and nothing is logged as an error', !@errors);
@accepted = ();
check('one that was not is not', sendTheEmail({EmailTo => 'you@example.com'}, 'subject', 'body') == 0);
check('and the log names the mail server', @errors == 1 && $errors[0] =~ /mail\.example\.com/);

@accepted = ('me@example.com');
check('the test email goes to the address given', sendTestEmail('me@example.com') == 1 && $sent{To} eq 'me@example.com');
check('through the mail server of the options', $sent{Host} eq 'mail.example.com');
$Config{ZM_FROM_EMAIL} = '';
check('and not without an address to send from', sendTestEmail('me@example.com') == 0);
check('both ways of sending without the newer modules notice a refusal', (() = $src =~ /->smtpsend\(/g) == 1);

exit($failures ? 1 : 0);
