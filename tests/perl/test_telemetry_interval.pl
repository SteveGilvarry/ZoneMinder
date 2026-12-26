#!/usr/bin/perl
use strict;
use warnings;
use FindBin;

my $failures = 0;
my $passes = 0;

sub check {
  my ($name, $got, $want) = @_;
  if ((defined $got ? $got : '<undef>') eq (defined $want ? $want : '<undef>')) {
    $passes++;
    print "ok - $name\n";
  } else {
    $failures++;
    print "FAIL - $name\n  got:  ".(defined $got ? $got : '<undef>')."\n  want: ".(defined $want ? $want : '<undef>')."\n";
  }
}

my $source = do {
  open(my $fh, '<', "$FindBin::Bin/../../scripts/zmtelemetry.pl.in")
    or die "Can't open zmtelemetry.pl.in: $!";
  local $/;
  <$fh>;
};

my ($block) = $source =~ /(if\s*\(defined\s*\$interval\)\s*\{.*?\n\}\s*else\s*\{.*?\n\})/s;
die "Could not extract interval validation logic from zmtelemetry.pl.in" unless $block;

sub run_validation {
  my ($interval_in) = @_;
  my $interval = $interval_in;
  my $fatal;
  no warnings 'once';
  local *Fatal = sub { $fatal = $_[0]; die "FATAL: $_[0]\n"; };
  eval $block;
  return ($interval, $fatal);
}

# 1. CLI --interval checks
{
  my ($inv, $fat) = run_validation('86400');
  check('--interval with valid integer', $inv, 86400);
  check('--interval with valid integer has no fatal', $fat, undef);

  ($inv, $fat) = run_validation('24*60*60');
  check('--interval with valid arithmetic expression', $inv, 86400);
  check('--interval with arithmetic expression has no fatal', $fat, undef);

  ($inv, $fat) = run_validation('bad');
  check('--interval with non-arithmetic characters triggers regex Fatal', $fat, '--interval must be a number of seconds or a simple arithmetic expression');

  ($inv, $fat) = run_validation('1/0');
  check('--interval with division by zero triggers positive number Fatal', $fat, '--interval must evaluate to a positive number of seconds');

  ($inv, $fat) = run_validation('(');
  check('--interval with parse error triggers positive number Fatal', $fat, '--interval must evaluate to a positive number of seconds');

  ($inv, $fat) = run_validation('0');
  check('--interval evaluating to 0 triggers positive number Fatal', $fat, '--interval must evaluate to a positive number of seconds');

  ($inv, $fat) = run_validation('-60');
  check('--interval evaluating to negative triggers positive number Fatal', $fat, '--interval must evaluate to a positive number of seconds');
}

# 2. Without --interval
{
  my ($inv, $fat) = run_validation(undef);
  check('without --interval it sends every 14 days', $inv, 14*24*60*60);
  check('and has no fatal', $fat, undef);
}

print "\n$passes passed, $failures failed\n";
exit($failures ? 1 : 0);
