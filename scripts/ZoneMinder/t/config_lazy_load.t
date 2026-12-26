use strict;
use warnings;
use Test::More;

# ZoneMinder::Config loads ZoneMinder::ConfigData, the definition and help text
# of every option, only in the functions that work on the Config table, rather
# than in every script that loads the config.

eval { require ZoneMinder::Config; 1 } or plan skip_all => "cannot load ZoneMinder::Config: $@";
plan tests => 18;

ok(!$INC{'ZoneMinder/ConfigData.pm'}, 'loading the config does not load ConfigData');

# ConfigData is now compiled at run time, after Perl's INIT phase.
my @warnings;
local $SIG{__WARN__} = sub { push @warnings, $_[0] };

# Records what would go to the database.
my (@executed, @done);
{
  package FakeSth;
  sub new { my ($class, $rows) = @_; bless { rows => [ @{$rows || []} ] }, $class }
  sub execute { my $self = shift; push @executed, [ @_ ]; 1 }
  sub fetchrow_hashref { shift @{$_[0]{rows}} }
  sub finish { 1 }
  package FakeDbh;
  sub new { bless { AutoCommit => 1, rows => $_[1] }, $_[0] }
  sub prepare_cached { FakeSth->new($_[0]{rows}) }
  sub selectall_hashref {
    return { ZM_AUTH_HASH_SECRET => { Name => 'ZM_AUTH_HASH_SECRET', Private => 0, System => 0 } };
  }
  sub do { push @done, $_[1]; 1 }
  sub errstr { '' }
}
my $rows = [
  { Name => 'ZM_OPT_USE_AUTH', Value => '' },
  { Name => 'ZM_LANG_DEFAULT', Value => 'de_de' },
  # Options that ConfigData no longer has
  { Name => 'ZM_GONE_SET', Value => '/dev/ttyUSB0', DefaultValue => '/dev/ttyS0', Type => 'string' },
  { Name => 'ZM_GONE_SAME', Value => '10', DefaultValue => '10', Type => 'integer' },
  { Name => 'ZM_GONE_BOOL', Value => '0', DefaultValue => 'no', Type => 'boolean' },
  { Name => 'ZM_GONE_SECRET', Value => 'hunter2', DefaultValue => '', Type => 'string', Private => 1 },
];
{
  no warnings 'redefine', 'once';
  *ZoneMinder::Database::zmDbConnect = sub { FakeDbh->new($rows) };
}

my $printed = '';
local *STDOUT;
open(STDOUT, '>', \$printed);

is(ZoneMinder::Config::loadConfigFromDB(), 2, 'loadConfigFromDB reads the rows');
like($printed, qr{^Option ZM_GONE_SET was removed\. It was set to '/dev/ttyUSB0', the default was '/dev/ttyS0'\.$}m,
  'a removed option that was changed is printed with its value');
unlike($printed, qr/ZM_GONE_SAME|ZM_GONE_BOOL/, 'one left at its default is not listed');
like($printed, qr/^2 more removed options were at their default\.$/m, 'but it is counted');
like($printed, qr/^Option ZM_GONE_SECRET was removed\. It had been changed, and its value is private\.$/m,
  'the value of a private option is not printed');
ok($INC{'ZoneMinder/ConfigData.pm'}, 'and loads ConfigData');

# Packages run zmupdate.pl -f before the migration that renames these
{
  my $before = $rows;
  my $value = sub { $ZoneMinder::ConfigData::options_hash{$_[0]}->{value} };
  $rows = [
    { Name => 'ZM_WEB_H_VIEWING_TIMEOUT', Value => '900', DefaultValue => '0', Type => 'integer' },
    { Name => 'ZM_WEB_H_AJAX_TIMEOUT', Value => '45000', DefaultValue => '10000', Type => 'integer' },
    { Name => 'ZM_WEB_L_AJAX_TIMEOUT', Value => '60000', DefaultValue => '30000', Type => 'integer' },
  ];
  $printed = '';
  ZoneMinder::Config::loadConfigFromDB();
  is_deeply([ $value->('ZM_WEB_VIEWING_TIMEOUT'), $value->('ZM_WEB_AJAX_TIMEOUT') ], [ 900, 45000 ],
    'an option with a new name keeps the value it had under the old one');
  unlike($printed, qr/ZM_WEB_H_/, 'and is not listed as removed');
  like($printed, qr/^Option ZM_WEB_L_AJAX_TIMEOUT was removed/m, 'the others are');
  $rows = [ { Name => 'ZM_WEB_AJAX_TIMEOUT', Value => '7000' }, { Name => 'ZM_WEB_H_AJAX_TIMEOUT', Value => '45000' } ];
  ZoneMinder::Config::loadConfigFromDB();
  is($value->('ZM_WEB_AJAX_TIMEOUT'), 7000, 'a value under the new name wins');
  $rows = $before;
  ZoneMinder::Config::loadConfigFromDB();
}
is($ZoneMinder::ConfigData::options_hash{ZM_OPT_USE_AUTH}{value}, '0', 'an empty boolean is read as 0');
is($ZoneMinder::ConfigData::options_hash{ZM_LANG_DEFAULT}{value}, 'de_de', 'a string is read as is');
ok(defined $ZoneMinder::ConfigData::options[0]{id}, 'the options were initialised');
is_deeply([ grep { /Too late to run INIT block/ } @warnings ], [], 'loading ConfigData at run time does not warn');

@executed = ();
is(ZoneMinder::Config::syncConfigFlags(), 1, 'syncConfigFlags updates the flags that differ');

@executed = ();
ZoneMinder::Config::saveConfigToDB();
is(scalar @executed, scalar @ZoneMinder::ConfigData::options, 'saveConfigToDB writes every option');
my ($auth) = grep { $_->[1] eq 'ZM_OPT_USE_AUTH' } @executed;
is($auth->[2], '0', 'and writes the boolean through dbValue');
