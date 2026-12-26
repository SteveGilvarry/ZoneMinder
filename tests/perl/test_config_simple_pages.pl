#!/usr/bin/perl
use strict;
use warnings;
use FindBin;

my $src = "$FindBin::Bin/../../scripts/ZoneMinder/lib/ZoneMinder/ConfigData.pm.in";
open(my $fh, '<', $src) or die "Can't open $src: $!";
my $code = do { local $/; <$fh> };
close($fh);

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
# Options lists a tab it does not know under the raw name of the category
my $skin = do { open(my $in, '<', "$FindBin::Bin/../../web/skins/classic/includes/functions.php") or die $!; local $/; <$in> };
my %tabs = map { $_ => 1 } qw(dynamic dnsmasq);
$tabs{$_} = 1 foreach map { /'(\w+)'/g } $skin =~ /\$categoryDisplayOrder(?: =|, \[)(.*?)\]/gs;
foreach my $option (@options) {
  my $category = $option->{category} // '';
  my ($tab, $page, @rest) = split('/', $category, -1);
  my @wrong;
  push @wrong, 'has no tab' if !defined($tab) or $tab !~ /^\w+$/;
  push @wrong, "is on the tab '$tab', which Options does not list" if defined($tab) and !$tabs{$tab};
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
my %options = map { ($_->{name}, $_) } @options;

# ZoneMinder writes these itself, so they are on no page and in no search
foreach my $name (grep { /^ZM_DYN_/ } keys %options) { check_internal($name) }
check_internal($_) foreach qw(ZM_SHOW_PRIVACY ZM_TELEMETRY_UUID ZM_TELEMETRY_LAST_UPLOAD);
sub check_internal {
  my ($name) = @_;
  return if $options{$name}{category} eq 'dynamic' and $options{$name}{readonly};
  $failures ++;
  print "FAIL - $name can be seen or changed in Options\n";
}

# An upgrade sets Category from this list, and only zmupdate.pl -f reads ConfigData
{
  open(my $fh, '<', "$FindBin::Bin/../../db/zm_update-1.39.64.sql") or die "Can't open the migration: $!";
  local $/;
  my $sql = <$fh>;
  my %migrated;
  while ($sql =~ /SET `Category` = '([^']+)'\s+WHERE `Name` IN \(([^)]+)\)/g) {
    my ($category, $names) = ($1, $2);
    $migrated{$_} = $category foreach $names =~ /'(\w+)'/g;
  }
  foreach my $option (grep { $_->{category} =~ m{/|^dynamic$} and $_->{name} !~ /DONATE|SHOW_PRIVACY/ } @options) {
    next if ($migrated{$option->{name}} // '') eq $option->{category};
    $failures ++;
    print "FAIL - migration 1.39.64 does not put $option->{name} in $option->{category}\n";
  }
}

# Each of these is of use with email alone
foreach my $name (qw(ZM_EMAIL_HOST ZM_FROM_EMAIL ZM_URL ZM_NEW_MAIL_MODULES ZM_SSMTP_MAIL)) {
  if (grep { $_->{name} eq 'ZM_OPT_MESSAGE' } @{$options{$name}{requires}}) {
    $failures ++;
    print "FAIL - $name cannot be changed unless ZM_OPT_MESSAGE is on\n";
  }
}
print $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
