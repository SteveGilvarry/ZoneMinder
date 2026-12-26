#!/usr/bin/perl
use strict;
use warnings;
use FindBin;

my $src = "$FindBin::Bin/../../scripts/ZoneMinder/lib/ZoneMinder/ConfigData.pm.in";
open(my $fh, '<', $src) or die "Can't open $src: $!";
my $code = do { local $/; <$fh> };
close($fh);
$code =~ s/\@OPT_FFMPEG\@/1/g;
$code =~ s/\@[A-Z_]+\@/x/g;

BEGIN { $INC{'ZoneMinder/Base.pm'} = 1; }
{
  package ZoneMinder::Base;
  our $VERSION = '0';
}
{
  local $SIG{__WARN__} = sub { warn @_ if $_[0] !~ /Too late to run INIT block/ };
  no warnings;
  eval "$code; 1" or die "Can't load ConfigData: $@";
}
my @options = do { no warnings 'once'; @ZoneMinder::ConfigData::options };
die 'no options loaded' unless @options > 100;


# A category is a tab, or a tab and the simple Options page that also shows the
# option, as in mail/alerts. A page that does not exist would hide the option
# from the simple pages without a word.

my %pages = map { $_ => 1 } qw(general login recordings alerts system);
my $failures = 0;
my $simple = 0;
my %tabs;
foreach my $option (@options) {
  my $category = $option->{category} // '';
  my ($tab, $page, @rest) = split('/', $category, -1);
  my @wrong;
  push @wrong, 'has no tab' if !defined($tab) or $tab !~ /^\w+$/;
  if (defined $page) {
    $simple ++;
    push @wrong, "names the page '$page', which does not exist" if !$pages{$page};
    push @wrong, 'has more than two parts' if @rest;
    my ($first) = split(/\n\s*\n/, ($option->{help} // '') =~ s/^\s+//r);
    push @wrong, 'has a first paragraph of help too long for its row' if length($first // '') > 300;
    push @wrong, 'has a label too long for its row' if length($option->{description}) > 40;
  }
  push @wrong, 'does not fit the Category column' if length($category) > 32;
  foreach (@wrong) {
    $failures ++;
    print "FAIL - $option->{name} $_\n";
  }
}
if ($simple < 20) {
  $failures ++;
  print "FAIL - only $simple options are on a simple page\n";
}
# Each of these is of use with email alone
my %options = map { ($_->{name}, $_) } @options;
foreach my $name (qw(ZM_EMAIL_HOST ZM_FROM_EMAIL ZM_URL ZM_NEW_MAIL_MODULES ZM_SSMTP_MAIL)) {
  if (grep { $_->{name} eq 'ZM_OPT_MESSAGE' } @{$options{$name}{requires}}) {
    $failures ++;
    print "FAIL - $name cannot be changed unless ZM_OPT_MESSAGE is on\n";
  }
}
print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
