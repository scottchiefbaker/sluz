<?php

////////////////////////////////////////////////////////

$dir = dirname(__FILE__);
// Make the tests work from the CLI in any dir
chdir($dir);
include("$dir/../sluz.class.php");

// Treat any PHP warning/notice/deprecation as a test failure
error_reporting(E_ALL);
$php_diags = [];

set_error_handler(function ($errno, $errstr, $errfile, $errline) {
	global $php_diags;
	if (!(error_reporting() & $errno)) { return true; }

	$names = [
		E_WARNING         => 'E_WARNING',
		E_NOTICE          => 'E_NOTICE',
		E_DEPRECATED      => 'E_DEPRECATED',
		E_USER_ERROR      => 'E_USER_ERROR',
		E_USER_WARNING    => 'E_USER_WARNING',
		E_USER_NOTICE     => 'E_USER_NOTICE',
		E_USER_DEPRECATED => 'E_USER_DEPRECATED',
	];

	$name        = $names[$errno] ?? "E_$errno";
	$php_diags[] = "PHP $name: $errstr ($errfile #$errline)";

	return true;
});

////////////////////////////////////////////////////////

$sluz               = new sluz;
$sluz->debug        = 0;
$sluz->in_unit_test = true;

$simple = 0;
if (in_array('--simple', $argv ?? [])) {
	$simple = 1;
}

// Check if there is a filter at the command line: `php tests.php Name`,
// `php tests.php --filter Name`, `--filter=Name`, `-f Name`, or `-fName`
$filter = $_GET['filter'] ?? "";
$args   = array_slice($argv ?? [], 1);
foreach ($args as $i => $arg) {
	if ($arg === '--filter' || $arg === '-f') {
		$filter = $args[$i + 1] ?? "";
		break;
	} elseif (str_starts_with($arg, '--filter=')) {
		$filter = substr($arg, strlen('--filter='));
		break;
	} elseif (str_starts_with($arg, '-f') && !str_starts_with($arg, '--')) {
		$filter = substr($arg, 2);
		break;
	} elseif (!str_starts_with($arg, '-')) {
		$filter = $arg;
		break;
	}
}

// HTML only: show failed tests and the summary (query string `simple=1`)
$html_simple = !empty($_GET['simple']);

// Test counters
$pass_count = 0;
$fail_count = 0;
// ANSI colors and strings for testing output
$green    = "\033[38;5;10m";
$red      = "\033[38;5;9m";
$reset    = "\033[0m";
$white    = "\033[38;5;15m";
$ok_str   = $white . "[" . $green . "  OK  " . $reset . $white . "]" . $reset;
$fail_str = $white . "[" . $red   . " FAIL " . $reset . $white . "]" . $reset;

$hash = ['color' => 'yellow', 'age' => 43, 'book' => 'Dark Tower'];

$is_cli = (php_sapi_name() == "cli");

$sluz->assign('x'           , '7');
$sluz->assign('y'           , [2,4,6]);
$sluz->assign('key'         , 'val');
$sluz->assign('first'       , "Scott");
$sluz->assign('last'        , "Baker");
$sluz->assign('animal'      , "Kitten");
$sluz->assign('word'        , "cRaZy");
$sluz->assign('debug'       , 1);
$sluz->assign('array'       , ['one', 'two', 'three']);
$sluz->assign('cust'        , ['first' => 'Scott', 'last' => 'Baker']);
$sluz->assign('number'      , 15);
$sluz->assign('zero'        , 0);
$sluz->assign('members'     , [['first' => 'Scott', 'last' => 'Baker'], ['first' => 'Jason', 'last' => 'Doolis']]);
$sluz->assign('subarr'      , ['one' => [2,4,6], 'two' => [3,6,9]]);
$sluz->assign('arrayd'      , [[1,2],[3,4],[5,6]]);
$sluz->assign('empty'       , []);
$sluz->assign('php_version' , phpversion());
$sluz->assign('sluz_version', $sluz->version);
$sluz->assign('empty_string', '');
$sluz->assign('null'        , null);
$sluz->assign('true'        , true);
$sluz->assign('false'       , false);
$sluz->assign('single'      , ['only']);
$sluz->assign('obj'         , (object)['a' => 1, 'b' => 2]);
$sluz->assign('tpl_path'    , 'tpls/extra.stpl');
$sluz->assign('conf'		, [ 'main' => true, 'debug' => false ]);
$sluz->assign('deep'        , ['a' => ['b' => ['c' => 'deepval']]]);
$sluz->assign($hash);

$test_output = [];

sluz_test('Hello there'                              , 'Hello there', 'Basic #1 - Static string');
sluz_test('{$first}'                                 , 'Scott'      , 'Basic #2 - Basic variable');
sluz_test('{$bogus_var}'                             , ''           , 'Basic #3 - Missing variable');
sluz_test('{$animal|strtoupper}'                     , 'KITTEN'     , 'Basic #4 - PHP Modifier');
sluz_test('{$cust.first}'                            , 'Scott'      , 'Basic #5 - Hash Lookup');
sluz_test('{$array.1}'                               , 'two'        , 'Basic #6 - Array Lookup');

// Dot-notation precedence: a flat key matching the whole name wins when it exists
$dot_flat_0 = new sluz();
$dot_flat_0->in_unit_test = true;
$dot_flat_0->assign(['a.b' => 0, 'a' => ['b' => 'nested']]);
sluz_test('{$a.b}', '0', 'Dot #1 - Flat falsy 0 beats nested', $dot_flat_0);

$dot_flat_empty = new sluz();
$dot_flat_empty->in_unit_test = true;
$dot_flat_empty->assign(['a.b' => '', 'a' => ['b' => 'nested']]);
sluz_test('{$a.b}', '', 'Dot #2 - Flat empty string beats nested', $dot_flat_empty);

$dot_flat_false = new sluz();
$dot_flat_false->in_unit_test = true;
$dot_flat_false->assign(['a.b' => false, 'a' => ['b' => 'nested']]);
sluz_test('{$a.b}', '', 'Dot #3 - Flat false beats nested', $dot_flat_false);

$dot_flat_null = new sluz();
$dot_flat_null->in_unit_test = true;
$dot_flat_null->assign(['a.b' => null, 'a' => ['b' => 'nested']]);
sluz_test('{$a.b}', '', 'Dot #4 - Flat null beats nested', $dot_flat_null);

$dot_flat_truthy = new sluz();
$dot_flat_truthy->in_unit_test = true;
$dot_flat_truthy->assign(['a.b' => 'flat', 'a' => ['b' => 'nested']]);
sluz_test('{$a.b}', 'flat', 'Dot #5 - Flat truthy beats nested', $dot_flat_truthy);

$dot_nested = new sluz();
$dot_nested->in_unit_test = true;
$dot_nested->assign(['a' => ['b' => 'nested']]);
sluz_test('{$a.b}', 'nested', 'Dot #6 - No flat key uses nested', $dot_nested);

sluz_test('{$array|count}'                           , '3'          , 'Basic #7 - PHP Modifier array');
sluz_test('{$number + 3}'                            , '18'         , 'Basic #8 - Addition');
sluz_test('{$number * $debug}'                       , '15'         , 'Basic #9 - Multiplication of two vars');
sluz_test('{3}'                                      , '3'          , 'Basic #10 - Number literal');
sluz_test('{"Scott"}'                                , "Scott"      , 'Basic #11 - String literal');
sluz_test('{$x}'                                     , "7"          , 'Basic #12 - Single Character variable');
sluz_test('{$array[1]}'                              , 'two'        , 'Basic #13 - Array Lookup - PHP Syntax');
sluz_test('{$cust["last"]}'                          , 'Baker'      , 'Basic #14 - Hash Lookup - PHP Syntax');
sluz_test('{$last|default:\'123\'}'                  , 'Baker'      , 'Basic #15 - Default - Not Used');
sluz_test('{$zero|default:\'123\'}'                  , '0'          , 'Basic #16 - Default - Zero Not Used');
sluz_test('{$empty_string|default:\'123\'}'          , '123'        , 'Basic #17 - Default - Empty String');
sluz_test('{$null|default:\'123\'}'                  , '123'        , 'Basic #18 - Default - Null');
sluz_test('{$bogus_var|default:"?*%.|"}'             , '?*%.|'      , 'Basic #19 - Default - non word char');
sluz_test('{foo'                                     , 'ERROR-45821', 'Basic #20 - Unclosed block');
sluz_test('{$first'                                  , 'ERROR-45821', 'Basic #21 - Unclosed block variable');
sluz_test('{$cust.first|default:\'Jason\'}'          , 'Scott'      , 'Basic #22 - Hash with default value, not used');
sluz_test('{$cust.foo|default:\'Jason\'}'            , 'Jason'      , 'Basic #23 - Hash with default value, used');
sluz_test('{$array}'                                 , 'Array'      , 'Basic #24 - Array used as a scalar');
sluz_test('{$word|strtolower|ucfirst}'               , 'Crazy'      , 'Basic #25 - Chaining modifiers');
sluz_test('{$first|substr:2}'                        , 'ott'        , 'Basic #26 - PHP function with one param');
sluz_test('{$first|substr:2,2}'                      , 'ot'         , 'Basic #27 - PHP function with two params');
sluz_test('{if !$cust.age}unknown{else}{$age}{/if}'  , 'unknown'    , 'Basic #28 - Negated hash lookup');
sluz_test('{1.1234 + 2.3456}'                        , "3.469"      , 'Basic #29 - Simple math that returns floating point');
sluz_test('{$bogus_var|default:\'hello\'|strtoupper}', 'HELLO'      , 'Basic #30 - Default chained with modifier (empty var)');
sluz_test('{$last|default:\'nobody\'|strtoupper}'    , 'BAKER'      , 'Basic #31 - Default chained with modifier (non-empty var)');
sluz_test('{$number + $null}'                        , '15'         , 'Basic #32 - Mixed types: number + null');
sluz_test('{$number + $x}'                           , '22'         , 'Basic #33 - Mixed types: number + numeric string');

// Character class fix: forward slash and backslash in modifier arguments
sluz_test('{$empty_string|default:"N/A"}'         , 'N/A'              , 'Basic #34 - Default with forward slash (empty)');
sluz_test('{$first|default:"N/A"}'                , 'Scott'            , 'Basic #35 - Default with forward slash (non-empty)');
sluz_test('{$empty_string|default:"path/to/file"}', 'path/to/file'     , 'Basic #36 - Default with path containing slashes');
sluz_test('{$empty_string|default:"yes/no"}'      , 'yes/no'           , 'Basic #37 - Default with slash abbreviation');
sluz_test('{$empty_string|default:"C:\\"}'        , 'C:\\'             , 'Basic #38 - Default with forward slash');
sluz_test('{$x - 3}'                              , '4'                , 'Basic #39 - Subtraction on a variable');
sluz_test('{3 - $x}'                              , '-4'               , 'Basic #40 - Subtraction with leading constant');
sluz_test('{$x / 2}'                              , '3.5'              , 'Basic #41 - Division on a variable');
sluz_test('{$x % 3}'                              , '1'                , 'Basic #42 - Modulo on a variable');
sluz_test('{$x * 3}'                              , '21'               , 'Basic #43 - Multiplication on a variable');
sluz_test('{$first . " " . $last}'                , 'Scott Baker'      , 'Basic #44 - String concatenation');
sluz_test('{$x > 3 ? "yes" : "no"}'               , 'yes'              , 'Basic #45 - Ternary expression');
sluz_test('{$first }'                             , 'ERROR-50981'      , 'Basic #46 - Trailing whitespace inside braces is invalid');
sluz_test('{ $first }'                            , 'ERROR-50981'      , 'Basic #47 - Leading whitespace inside braces is invalid');
sluz_test('{ 3 + 4 }'                             , 'ERROR-50981'      , 'Basic #48 - Whitespace around expression is invalid');
sluz_test('{$zero}'                               , '0'                , 'Basic #49 - Direct output of zero (falsy)');
sluz_test('{$true}'                               , '1'                , 'Basic #50 - Direct output of true (falsy)');
sluz_test('{$false}'                              , ''                 , 'Basic #51 - Direct output of false (falsy)');
sluz_test('{$null}'                               , ''                 , 'Basic #52 - Direct output of null (falsy)');
sluz_test('{$deep.a.b.c}'                         , 'deepval'          , 'Basic #53 - Multi-level dot path (3 levels)');
sluz_test('{$deep.a.b.x|default:"dflt"}'          , 'dflt'             , 'Basic #54 - Multi-level dot path with default');
sluz_test('{$bogus_var|default:"a:b"}'            , 'a:b'              , 'Basic #55 - Default with colon inside quotes');
sluz_test('{$php_version}'                        , phpversion()       , 'Basic #56 - php_version assigned and asserted');
sluz_test('{$sluz_version}'                       , $sluz->version     , 'Basic #57 - sluz_version assigned and asserted');
sluz_test('{$empty|count}'                        , '0'                , 'Basic #58 - PHP Modifier array count on empty');
sluz_test('{$bogus_var|default:}'                 , 'ERROR-31558'      , 'Basic #59 - Default with empty value is invalid');
sluz_test('{$deep.a.b.x}'                         , ''                 , 'Basic #60 - Multi-level dot path missing key');
sluz_test('0'                                     , '0'                , 'Basic #61 - Standalone zero text block');
sluz_test('{$first}0{$last}'                      , 'Scott0Baker'      , 'Basic #62 - Standalone zero text block between variables');
sluz_test('0{$first}'                             , '0Scott'           , 'Basic #63 - Leading zero text block before variable');
sluz_test('{$first}0'                             , 'Scott0'           , 'Basic #64 - Trailing zero text block after variable');
sluz_test('{if $number}0{/if}'                    , '0'                , 'Basic #65 - Zero text block inside if');
sluz_test('x0'                                    , 'x0'               , 'Basic #66 - Text ending in zero is kept');
sluz_test('00'                                    , '00'               , 'Basic #67 - Text of two zeros is kept');
sluz_test('{'                                     , 'ERROR-45821'      , 'Basic #68 - Unclosed block at end of string');
sluz_test('hello {'                               , 'hello ERROR-45821', 'Basic #69 - Text then unclosed block at end');
sluz_test('{ foo '                                , 'ERROR-45821'      , 'Basic #70 - Leading block not disabled by trailing whitespace');

// assign() key handling: bulk arrays keep integer keys, bad keys hard-fail
$sluz->assign([5 => 'five', 'assign_key' => 'v']);
sluz_test('{$5}{$assign_key}', 'fivev', 'Assign #1 - Bulk assign keeps integer keys');

$sluz->assign(['assign_key' => 'new']);
sluz_test('{$assign_key}', 'new', 'Assign #2 - Bulk assign overwrites on collision');
sluz_test('{$5}', 'five', 'Assign #3 - Integer key survives a later bulk assign');

$bad_key_result = $sluz->assign(['x'], 'v');
sluz_test(strval($bad_key_result), 'ERROR-88201', 'Assign #4 - Non-scalar key reports error 88201');

// Default values must be quoted strings or numeric literals
sluz_test('{$bogus_var|default:foo}'              , 'ERROR-31558' , 'Default #1 - Unquoted bare word (empty var)');
sluz_test('{$first|default:foo}'                  , 'ERROR-31558' , 'Default #2 - Unquoted bare word (non-empty var)');
sluz_test('{$bogus_var|default:foo|strtoupper}'   , 'ERROR-31558' , 'Default #3 - Unquoted bare word chained with modifier');
sluz_test('{$bogus_var|default:$first}'           , 'ERROR-31558' , 'Default #4 - Variable as default is invalid');
sluz_test('{$bogus_var|default:0}'                , '0'           , 'Default #6 - Unquoted zero is numeric');
sluz_test('{$bogus_var|default:-1}'               , '-1'          , 'Default #7 - Negative number');
sluz_test('{$bogus_var|default:1.5}'              , '1.5'         , 'Default #8 - Float');
sluz_test('{$bogus_var|default:"say \"hi\""}'     , 'say "hi"'    , 'Default #9 - Escaped quote inside double quotes');

// Default applies only to null/missing/""; false, 0 are real values
$sluz->assign([
	'def_f' => false,
	'def_n' => null,
	'def_z' => 0,
	'def_e' => '',
	'def_x' => 'XV',
]);

sluz_test('{$def_f|default:"off"}'        , ''     , 'Default #10 - false is a real value, not replaced');
sluz_test('{$def_n|default:"none"}'       , 'none' , 'Default #11 - null uses the default');
sluz_test('{$def_z|default:"zero"}'       , '0'    , 'Default #12 - 0 is a real value, not replaced');
sluz_test('{$def_e|default:"empty"}'      , 'empty', 'Default #13 - empty string uses the default');
sluz_test('{$missing|default:"miss"}'     , 'miss' , 'Default #14 - missing variable uses the default');
sluz_test('{$missing|default:"$def_x"}'   , 'XV'   , 'Default #15 - default interpolates a set variable');
sluz_test('{$missing|default:"<$def_x>"}' , '<XV>' , 'Default #16 - default interpolation inside literal text');
sluz_test('{$def_e|default:"$def_x"}'     , 'XV'   , 'Default #17 - interpolated default on empty string');
sluz_test('{$def_f|default:"$def_x"}'     , ''     , 'Default #18 - false still not replaced by interpolated default');


// Escape modifier (XSS prevention)
$sluz->assign('xss', '<script>alert(1)</script>');

sluz_test('{$first|escape}'                      , 'Scott'                                           , 'Escape #1 - No special chars passthrough');
sluz_test('{$xss|escape}'                        , '&lt;script&gt;alert(1)&lt;/script&gt;'           , 'Escape #2 - HTML encoding');
sluz_test('{$xss|escape:"html"}'                 , '&lt;script&gt;alert(1)&lt;/script&gt;'           , 'Escape #3 - Explicit HTML');
sluz_test('{$xss|escape:"url"}'                  , '%3Cscript%3Ealert%281%29%3C%2Fscript%3E'         , 'Escape #4 - URL encoding');
sluz_test('{$xss|escape:"js"}'                   , '"\u003Cscript\u003Ealert(1)\u003C\/script\u003E"', 'Escape #5 - JS encoding');
sluz_test('{$null|default:"safe"|escape}'        , 'safe'                                            , 'Escape #6 - Default chained with escape');
sluz_test('{$empty_string|default:"text"|escape}', 'text'                                            , 'Escape #7 - Default with escape on empty');
sluz_test('{$first|escape:"invalid"}'            , "Unknown escape type 'invalid' #65491"            , 'Escape #8 - Invalid escape type');
sluz_test('{$array|escape}'                      , 'Array'                                           , 'Escape #9 - Array input, no PHP diagnostic');

// Auto-escape tests (separate sluz instance with setEscapeHtml enabled)
$ae = new sluz();
$ae->in_unit_test = true;
$ae->setEscapeHtml(true);
$ae->assign('xss'  , '<script>alert(1)</script>');
$ae->assign('first', 'Scott');
$ae->assign('safe' , 'hello');
$ae->assign('array', ['one', 'two', 'three']);
$ae->assign('pad'  , '<b>');

sluz_auto_escape_test('{$xss}'                            , '&lt;script&gt;alert(1)&lt;/script&gt;'  , 'Auto Escape #1 - Variable auto-escaped');
sluz_auto_escape_test('{$xss|escape}'                     , '&lt;script&gt;alert(1)&lt;/script&gt;'  , 'Auto Escape #2 - Explicit escape, no double-escape');
sluz_auto_escape_test('{$xss|escape:"url"}'               , '%3Cscript%3Ealert%281%29%3C%2Fscript%3E', 'Auto Escape #3 - Explicit URL escape not overridden');
sluz_auto_escape_test('{$xss|strtoupper}'                 , '&lt;SCRIPT&gt;ALERT(1)&lt;/SCRIPT&gt;'  , 'Auto Escape #4 - Modifier then auto-escape');
sluz_auto_escape_test('{$xss|raw}'                        , '<script>alert(1)</script>'              , 'Auto Escape #5 - raw opt-out');
sluz_auto_escape_test('{$first}'                          , 'Scott'                                  , 'Auto Escape #6 - Safe string passthrough');
sluz_auto_escape_test('{$safe}'                           , 'hello'                                  , 'Auto Escape #7 - Safe string passthrough');
sluz_auto_escape_test('{$x + 3}'                          , '3'                                      , 'Auto Escape #8 - Expression block not escaped');
sluz_auto_escape_test('{$array}'                          , 'Array'                                  , 'Auto Escape #9 - Array as scalar under auto-escape');
sluz_auto_escape_test('{$empty_string|default:"<b>x</b>"}', '&lt;b&gt;x&lt;/b&gt;'                   , 'Auto Escape #10 - Default value is escaped');
sluz_auto_escape_test('{$bogus_var|default:"<b>...</b>"}' , '&lt;b&gt;...&lt;/b&gt;'                 , 'Auto Escape #11 - Default escapes even when var empty');
sluz_auto_escape_test('{$pad|str_pad:10,"raw"}'           , '&lt;b&gt;rawrawr'                       , 'Auto Escape #12 - Param containing raw does not opt out');
sluz_auto_escape_test('{$xss|escape|strtoupper}'          , '&LT;SCRIPT&GT;ALERT(1)&LT;/SCRIPT&GT;'  , 'Auto Escape #13 - No double-escape when chained after escape');

// Safe mode tests (separate sluz instance with setSafeMode enabled).
// Nothing is ever eval()'d and only the built-in modifiers (default, escape,
// raw) may run — everything else becomes the literal placeholder
// 'safe mode enabled'. Complex {if}/{elseif} conditions the fast path can't
// handle fail closed (branch skipped).
$sm = new sluz();
$sm->in_unit_test = true;
$sm->setSafeMode(true);
$sm->assign('first'   , 'Scott');
$sm->assign('cust'    , ['name' => ['first' => 'Scott']]);
$sm->assign('items'   , ['a', 'b', 'c']);
$sm->assign('count'   , 5);
$sm->assign('flag_a'  , 1);
$sm->assign('flag_b'  , 1);
$sm->assign('cmd'     , 'echo hi');
$sm->assign('tpl_path', 'tpls/extra.stpl');

// Plain variables, dot-notation, foreach, and literal never touch eval()
sluz_test('{$first}'                                    , 'Scott'             , 'Safe Mode #1 - Plain variable still renders', $sm);
sluz_test('{$cust.name.first}'                          , 'Scott'             , 'Safe Mode #2 - Dotted variable still renders', $sm);
sluz_test('{foreach $items as $item}-{$item}{/foreach}' , '-a-b-c'            , 'Safe Mode #3 - foreach still renders', $sm);
sluz_test('{literal}{$x}{/literal}'                     , '{$x}'              , 'Safe Mode #4 - literal passes through', $sm);

// Simple {if} conditions are handled by the fast path (no eval) and still work
sluz_test('{if $first}YES{/if}'                         , 'YES'               , 'Safe Mode #5 - Simple truthy condition', $sm);
sluz_test('{if $count == 5}FIVE{/if}'                   , 'FIVE'              , 'Safe Mode #6 - Simple comparison', $sm);
sluz_test('{if $count == 4}A{else}B{/if}'               , 'B'                 , 'Safe Mode #7 - Simple comparison falls to else', $sm);

// Complex conditions fail CLOSED — the branch is skipped, never eval()'d,
// even though both flags are truthy
sluz_test('{if $flag_a && $flag_b}NEVER{/if}'           , ''                  , 'Safe Mode #8 - Complex condition fails closed', $sm);
sluz_test('{if $flag_a && $flag_b}NEVER{else}FB{/if}'   , 'FB'                , 'Safe Mode #9 - Complex condition falls to else', $sm);
sluz_test('{if $flag_a && $flag_b}N{elseif $count == 5}E{else}L{/if}', 'E'    , 'Safe Mode #10 - Falls through to evaluable elseif', $sm);

// Only the library's built-in modifiers may run; anything else stays blocked
sluz_test('{$first|strtoupper}'                         , 'safe mode enabled' , 'Safe Mode #11 - Non-built-in modifier blocked', $sm);
sluz_test('{$bogus_var|default:"fallback"}'             , 'fallback'          , 'Safe Mode #12 - default allowed with literal value', $sm);
sluz_test('{$first|strtoupper|escape}'                  , 'safe mode enabled' , 'Safe Mode #13 - Chain blocked by non-built-in link', $sm);
sluz_test('{$cmd|shell_exec}'                           , 'safe mode enabled' , 'Safe Mode #14 - shell_exec never runs', $sm);

// Expression blocks never eval()
sluz_test('{$count + 3}'                                , 'safe mode enabled' , 'Safe Mode #15 - Arithmetic expression blocked', $sm);
sluz_test('{3 + 4}'                                     , 'safe mode enabled' , 'Safe Mode #16 - Literal arithmetic blocked', $sm);
sluz_test('{"a" . "b"}'                                 , 'safe mode enabled' , 'Safe Mode #17 - String concatenation blocked', $sm);

// Code execution attempts become the placeholder, nothing runs
sluz_test('{getcwd()}'                                  , 'safe mode enabled' , 'Safe Mode #18 - Function call blocked', $sm);
sluz_test('{system("id")}'                              , 'safe mode enabled' , 'Safe Mode #19 - system() blocked', $sm);

// Literal includes still load; variable include paths fail (documented quirk)
sluz_test("{include file='tpls/extra.stpl'}"             , '/e1ab49cf/'        , 'Safe Mode #20 - Literal include still loads', $sm);
sluz_test("{include file='tpls/extra.stpl' secret='sm1'}", '/sm1/'             , 'Safe Mode #21 - Include with literal extra var', $sm);
sluz_test('{include file="$tpl_path"}'                   , 'ERROR-18485'       , 'Safe Mode #22 - Variable include path fails (documented quirk)', $sm);

// Safe mode + auto-escape: plain vars still escape, |escape now runs
$sm_esc = new sluz();
$sm_esc->in_unit_test = true;
$sm_esc->setSafeMode(true);
$sm_esc->setEscapeHtml(true);
$sm_esc->assign('user_input', '<script>alert(1)</script>');

sluz_test('{$user_input}'       , '&lt;script&gt;alert(1)&lt;/script&gt;', 'Safe Mode #23 - Auto-escape still applies to plain vars', $sm_esc);
sluz_test('{$user_input|escape}', '&lt;script&gt;alert(1)&lt;/script&gt;', 'Safe Mode #24 - |escape allowed, no double-escape', $sm_esc);

// {include} in safe mode: paths must resolve inside the root (CWD here).
// Absolute, traversal, and Windows-drive names are rejected outright —
// before the file is ever read.
sluz_test('{include file="/etc/hostname"}'         , 'ERROR-52893'     , 'Safe Mode #25 - Absolute include path rejected'           , $sm);
sluz_test('{include file="../../../../etc/passwd"}', 'ERROR-52893'     , 'Safe Mode #26 - Traversal rejected'                       , $sm);
sluz_test('{include file="..\..\etc\passwd"}'      , 'ERROR-52893'     , 'Safe Mode #27 - Backslash traversal rejected'             , $sm);
sluz_test("{include file='C:\\boot.ini'}"          , 'ERROR-52893'     , 'Safe Mode #28 - Windows drive path rejected'              , $sm);
sluz_test("{include file='tpls/extra.stpl\0'}"     , 'ERROR-52893'     , 'Safe Mode #29 - Null byte rejected with no PHP diagnostic', $sm);
sluz_test("{include file='tpls/loop.stpl'}"        , 'LOOP-ERROR-52894', 'Safe Mode #30 - Circular include rejected'                , $sm);

// Symlink escape: a clean name inside the root pointing outside is caught
// by realpath containment. Skipped silently where symlinks can't be made.
$sm_link = 'tpls/symtest.stpl';
if (@symlink(dirname(__FILE__) . '/../sluz.class.php', $sm_link)) {
	sluz_test("{include file='$sm_link'}", 'ERROR-52893', 'Safe Mode #31 - Symlink escape rejected', $sm);
	@unlink($sm_link);
}

// Built-in modifiers (escape, raw) are pure library functions — safe mode
// lets them run. Everything else stays the placeholder, and a chain is
// blocked as a whole if any link is not a built-in.
sluz_test('{$first|escape}'                , 'Scott'                             , 'Safe Mode #32 - escape allowed'                             , $sm);
sluz_test('{$first|raw}'                   , 'Scott'                             , 'Safe Mode #33 - raw allowed'                                , $sm);
sluz_test('{$first|escape:"url"}'          , 'Scott'                             , 'Safe Mode #34 - escape with literal param'                  , $sm);
sluz_test('{$first|escape:"bogus"}'        , "Unknown escape type 'bogus' #65491", 'Safe Mode #35 - Unknown escape type reports normally'       , $sm);
sluz_test('{$first|ESCAPE}'                , 'Scott'                             , 'Safe Mode #36 - Built-in name is case-insensitive'          , $sm);
sluz_test('{$first|escape|raw}'            , 'Scott'                             , 'Safe Mode #37 - Chained built-ins run'                      , $sm);
sluz_test('{$first|raw|strtoupper}'        , 'safe mode enabled'                 , 'Safe Mode #38 - Good link then blocked link'                , $sm);
sluz_test('{$bogus_var|default:"$first"}'  , 'safe mode enabled'                 , 'Safe Mode #39 - Non-literal default degrades to placeholder', $sm);
sluz_test('{$user_input|raw}'              , '<script>alert(1)</script>'         , 'Safe Mode #40 - raw opts out of auto-escape'                , $sm_esc);
sluz_test('{$bogus_var|default:"<b>x</b>"}', '&lt;b&gt;x&lt;/b&gt;'              , 'Safe Mode #41 - default value is auto-escaped'              , $sm_esc);

// User defined functions
sluz_test('{$word|truncate:3}'           , 'cRa'        , 'Custom function #1 - Modifier with param');
sluz_test('{$last|truncate:4|truncate:2}', 'Ba'         , 'Custom function #2 - Two modifiers with params');
sluz_test('{$y|join_comma}'              , '2, 4, 6'    , 'Custom function #3 - Function with default param');
sluz_test('{$y|join_comma:9}'            , '29496'      , 'Custom function #4 - Function with integer param');
sluz_test('{$y|join_comma:"*"}'          , '2*4*6'      , 'Custom function #5 - Function with string param');
sluz_test('{$y|join_comma:"|"}'          , '2|4|6'      , 'Custom function #6 - Function with string param pipe');
sluz_test('{$y|join_comma:", "}'         , '2, 4, 6'    , 'Custom function #7 - Function with string param pipe comma');
sluz_test('{$y|join_comma:"\'"}'         , "2'4'6"      , 'Custom function #8 - Function with string param pipe single quote');
sluz_test('{$y|join_comma:"; "}'         , "2; 4; 6"    , 'Custom function #9 - Function with string param and space');
sluz_test("{\$y|join_comma:\"\t\"}"      , "2\t4\t6"    , 'Custom function #10 - Function with string param and tab');
sluz_test('{$word|truncate:"abc"}'       , 'ERROR-58200', 'Custom function #11 - TypeError in modifier');
sluz_test('{$word|nonexistent_func}'     , 'ERROR-47204', 'Custom function #12 - Unknown modifier function');
sluz_test('{$word|throws_exception}'     , 'ERROR-79134', 'Custom function #13 - Exception in modifier');
sluz_test('{$word|throws_value_error}'   , 'ERROR-79134', 'Custom function #14 - ValueError (non-Exception Error) in modifier');
sluz_test('{$y|join_comma:;}'            , 'ERROR-31558', 'Custom function #15 - Invalid function param');
sluz_test('{$y|join_comma:abc}'          , 'ERROR-31558', 'Custom function #16 - Unquoted word param');
sluz_test('{$y|join_comma:0}'            , '20406'      , 'Custom function #17 - Unquoted zero param');
sluz_test('{$y|join_comma:-1}'           , '2-14-16'    , 'Custom function #18 - Unquoted negative int param');
sluz_test('{$y|join_comma:1.5}'          , '21.541.56'  , 'Custom function #19 - Unquoted float param');

// Bare functions must return a string
sluz_test('{hello_world()}' , "Hello world", 'Function #1 - Hello world');
sluz_test('{return_false()}', "ERROR-18933", 'Function #2 - Return false');
sluz_test('{return_null()}' , "ERROR-18933", 'Function #3 - Return null');

// Generic blocks EXPECTED to return an error
sluz_test('{junk}'           , "ERROR-73467", 'Error #1 - bare string');
sluz_test('{junk(}'          , "ERROR-18933", 'Error #2 - string with action char');
sluz_test('{$number + array}', "ERROR-18933", 'Error #3 - syntax error');
sluz_test('{if debug}'       , "ERROR-73467", 'Error #4 - syntax error');

// Runtime errors previously escaped peval() as uncaught PHP fatals
sluz_test('{undefined_func()}'                            , 'ERROR-18933', 'Error #5 - call to undefined function');
sluz_test('{1/0}'                                         , 'ERROR-18933', 'Error #6 - division by zero');
sluz_test('{if $first == Scott}YES{/if}'                  , 'ERROR-18933', 'Error #7 - undefined constant in condition');
sluz_test('{if $bogus_var}A{elseif $first == Scott}B{/if}', 'ERROR-18933', 'Error #8 - undefined constant in elseif');

// Unclosed control blocks must yield 45821 with no leaked payload
sluz_test('{if $x}foo'                                     , 'ERROR-45821', 'Error #9 - unclosed if');
sluz_test('{if $x}foo{else}bar'                            , 'ERROR-45821', 'Error #10 - unclosed if with else');
sluz_test('{foreach $array as $item}foo'                   , 'ERROR-45821', 'Error #11 - unclosed foreach');
sluz_test('{literal}foo'                                   , 'ERROR-45821', 'Error #12 - unclosed literal');

sluz_test('{if $debug}DEBUG{/if}'                                             , 'DEBUG'   , 'If #1 - Simple');
sluz_test('{if $bogus_var}DEBUG{/if}'                                         , ''        , 'If #2 - Missing var');
sluz_test('{if $debug}{$first}{/if}'                                          , 'Scott'   , 'If #3 - Variable as payload');
sluz_test('{if $debug}{if $debug}FOO{/if}{/if}'                               , 'FOO'     , 'If #4 - Nested');
sluz_test('{if $x}{if $null}yes{else}no{/if}{/if}'                            , 'no'      , 'If #5 - Nested with else');
sluz_test('{if $one}{if $name}Yes{else}No{/if}{else}Unknown{/if}'             , 'Unknown' , 'If #6 - Nested with two elses');
sluz_test('{if $bogus_var}YES{else}NO{/if}'                                   , 'NO'      , 'If #7 - Else');
sluz_test('{if $cust.first}{$cust.first}{/if}'                                , 'Scott'   , 'If #8 - Hash lookup');
sluz_test('{if $number > 10}GREATER{/if}'                                     , 'GREATER' , 'If #9 - Comparison');
sluz_test('{if $bogus_var || $key}KEY{/if}'                                   , 'KEY'     , 'If #10 - ||');
sluz_test('{if $number === 15 && $debug}YES{/if}'                             , 'YES'     , 'If #11 - Two comparisons');
sluz_test('{if !$verbose}QUIET{/if}'                                          , 'QUIET'   , 'If #12 - Negated comparison');
sluz_test('{if ($zero || $number > 10)}YES{/if}'                              , 'YES'     , 'If #13 - Parens');
sluz_test('{if count($array) > 2}YES{/if}'                                    , 'YES'     , 'If #14 - PHP function conditional');
sluz_test('{if $debug}{$key}{$last}{/if}'                                     , 'valBaker', 'If #15 - Two block payload');
sluz_test('{if $debug}ONE{else}TWO{/if}'                                      , 'ONE'     , 'If #16 - Else not needed');
sluz_test('{if $zero}1{elseif $debug}2{else}3{/if}'                           , '2'       , 'If #17 - Elseif');
sluz_test('{if $key}{if $one}one{elseif $x}X{else}ELSE{/if}{/if}'             , 'X'       , 'If #18 - Nested if with elseif');
sluz_test('{if $number}1{if $key}2{/if}3{/if}'                                , '123'     , 'If #19 - Nested if leading/trailing chars');
sluz_test('{if $true}123{else}456{/if}'                                       , '123'     , 'If #20 - Boolean');
sluz_test('{if !$true}123{else}456{/if}'                                      , '456'     , 'If #21 - Boolean inverted');
sluz_test('{if $conf.main}123{else}456{/if}'                                  , '123'     , 'If #22 - Hash boolean');
sluz_test('{if !$conf.main}123{else}456{/if}'                                 , '456'     , 'If #23 - Hash boolean inverted');
sluz_test('{if !$zero}123{else}456{/if}'                                      , '123'     , 'If #24 - Negated zero (falsy)');
sluz_test('{if !$false}123{else}456{/if}'                                     , '123'     , 'If #25 - Negated false (falsy)');
sluz_test('{if !$null}123{else}456{/if}'                                      , '123'     , 'If #26 - Negated null (falsy)');
sluz_test('{if !$empty_string}123{else}456{/if}'                              , '123'     , 'If #27 - Negated empty string (falsy)');
sluz_test('{if $x}{if $y}yes{/if}{else}no{/if}'                               , 'yes'     , 'If #28 - Nested if with an else');
sluz_test('{if true}a{else}b{if true}c{/if}{/if}'                             , 'a'       , 'If #29 - Nested with true');
sluz_test('{if false}a{else}b{if true}c{/if}{/if}'                            , 'bc'      , 'If #30 - Nested with false');
sluz_test('{if true}{/if}'                                                    , ''        , 'If #31 - If with "" for payload');
sluz_test('{if $zero}1{elseif $bogus_var}2{elseif $debug}3{else}4{/if}'       , '3'       , 'If #32 - Multiple elseif');
sluz_test('{if $first == "Scott"}YES{else}NO{/if}'                            , 'YES'     , 'If #33 - Double-quoted string comparison');
sluz_test('{if $number + 2 > 10}YES{/if}'                                     , 'YES'     , 'If #34 - Arithmetic in condition (true)');
sluz_test('{if $number - 20 > 10}YES{/if}'                                    , ''        , 'If #35 - Arithmetic in condition (false)');
sluz_test("{if \$debug}\nYES\n{else}\nNO\n{/if}"                              , "YES\n"   , 'If #36 - if/else tags on own lines (no extra leading \\n)');
sluz_test("{if \$bogus_var}\nONE\n{elseif \$debug}\nTWO\n{else}\nTHREE\n{/if}", "TWO\n"   , 'If #37 - if/elseif/else tags on own lines (no extra leading \\n)');
sluz_test('{if $zero}1{elseif $debug}2{/if}'                                  , '2'       , 'If #38 - Elseif without else (true)');
sluz_test('{if $zero}1{elseif $bogus_var}2{/if}'                              , ''        , 'If #39 - Elseif without else (false)');
sluz_test('{if $conf.main}YES{/if}'                                           , 'YES'     , 'If #40 - Dotted condition fast path');
sluz_test('{if $number != 10}YES{/if}'                                        , 'YES'     , 'If #41 - Fast path != (true)');
sluz_test('{if $number !== 15}YES{/if}'                                       , ''        , 'If #42 - Fast path !== (false, same value)');
sluz_test('{if $number >= 15}YES{/if}'                                        , 'YES'     , 'If #43 - Fast path >= (true)');
sluz_test('{if $number <= 14}YES{/if}'                                        , ''        , 'If #44 - Fast path <= (false)');
sluz_test('{if $number < 20}YES{/if}'                                         , 'YES'     , 'If #45 - Fast path < (true)');
sluz_test('{if $number > 20}YES{/if}'                                         , ''        , 'If #46 - Fast path > (false)');
sluz_test('{if $number > $x}YES{/if}'                                         , 'YES'     , 'If #47 - Fast path var-vs-var (15 > 7)');
sluz_test('{if $x == $x}YES{/if}'                                             , 'YES'     , 'If #48 - Fast path var-vs-var equality');
sluz_test("{if \$first == 'Scott'}YES{else}NO{/if}"                           , 'YES'     , 'If #49 - Single-quoted string comparison');
sluz_test('{if $bogus_var}{elseif $cust.first}X{/if}'                         , 'X'       , 'If #50 - Elseif with dotted variable');
sluz_test('{if $bogus}{elseif $subarr.one.0}Y{/if}'                           , 'Y'       , 'If #51 - Elseif with multi-level dotted variable');
sluz_test('{if 1}YES{/if}'                                                    , 'YES'     , 'If #52 - Numeric literal condition true');
sluz_test('{if 0}YES{/if}'                                                    , ''        , 'If #53 - Numeric literal condition false');

// Inline {if} blocks: the newline that ends their line is content and
// must survive. Block-style blocks swallow it (their content already
// ends with a newline of its own).
sluz_test("Two:{if \$debug}YES - {\$key}{/if}\nThree: end\n" , "Two:YES - val\nThree: end\n", 'If #54 - Inline if keeps the trailing newline');
sluz_test("Two:{if \$zero}YES{else}NO{/if}\nThree: end\n"    , "Two:NO\nThree: end\n"       , 'If #55 - Inline if/else keeps the trailing newline');
sluz_test("A{if \$debug}B{if \$debug}C{/if}D{/if}E\n"        , "ABCDE\n"                    , 'If #56 - Nested inline if keeps the trailing newline');
sluz_test("{if \$debug}\nYES\n{/if}\nThree: end\n"           , "YES\nThree: end\n"          , 'If #57 - Block style if swallows the trailing newline');
sluz_test("{if \$zero}\nYES\n{else}\nNO\n{/if}\nThree: end\n", "NO\nThree: end\n"           , 'If #58 - Block style if/else swallows the trailing newline');
sluz_test("{if \$debug}{/if}\nThree: end\n"                  , "Three: end\n"               , 'If #59 - Empty if payload swallows the trailing newline');
sluz_test("Two:{if \$debug}YES{/if}"                         , "Two:YES"                    , 'If #60 - Inline if at end of template');

sluz_test('{foreach $array as $num}{$num}{/foreach}'                         , 'onetwothree'            , 'Foreach #1 - Simple');
sluz_test("{foreach \$array as \$num}\n{\$num}\n{/foreach}"                  , "one\ntwo\nthree\n"      , 'Foreach #2 - Simple with whitespace');
sluz_test('{foreach $members as $x}{$x.first}{/foreach}'                     , 'ScottJason'             , 'Foreach #3 - Hash');
sluz_test('{foreach $arrayd as $x}{$x.1}{/foreach}'                          , '246'                    , 'Foreach #4 - Array');
sluz_test('{foreach $arrayd as $key => $val}{$key}:{$val.0}{/foreach}'       , '0:11:32:5'              , 'Foreach #5 - Key/val array');
sluz_test('{foreach $members as $id => $x}{$id}{$x.first}{/foreach}'         , '0Scott1Jason'           , 'Foreach #6 - Key/val hash');
sluz_test('{foreach $subarr.one as $id}{$id}{/foreach}'                      , '246'                    , 'Foreach #7 - Hash key');
sluz_test('{foreach $bogus_var as $x}one{/foreach}'                          , ''                       , 'Foreach #8 - Missing var');
sluz_test('{foreach $empty as $x}one{/foreach}'                              , ''                       , 'Foreach #9 - Empty array');
sluz_test('{foreach $array as $i => $x}{$i}{$x}{/foreach}'                   , '0one1two2three'         , 'Foreach #10 - One char variables');
sluz_test('{foreach $array as $i => $x}{if $x}{$x}{/if}{/foreach}'           , 'onetwothree'            , 'Foreach #11 - Foreach with nested if');
sluz_test('{foreach $arrayd as $i => $x}{if $x.1}{$x.1}{/if}{/foreach}'      , '246'                    , 'Foreach #12 - Foreach with nested if (array)');
sluz_test('{foreach $null as $x}one{/foreach}'                               , ''                       , 'Foreach #13 - Null');
sluz_test('{foreach $first as $x}{$first}{/foreach}'                         , 'Scott'                  , 'Foreach #14 - Scalar');
sluz_test('{foreach $array as $i}{foreach $array as $i}x{/foreach}{/foreach}', 'xxxxxxxxx'              , 'Foreach #15 - Nested');

// These tests make sure that the foreach above that sets $i and $x don't persist after
sluz_test('{$x}'                                                             , '7'                      , 'Foreach #16 - NOT overwrite variable - previously set');
sluz_test('{$i}'                                                             , ''                       , 'Foreach #17 - NOT overwrite variable - no initial value');
// End of persistence foreach tests

sluz_test('{foreach $y as $z}{$z}{/foreach}'                                    , '246'                    , 'Foreach #18 - Foreach one char key');
sluz_test('{foreach $array as $x}{if $__FOREACH_FIRST}FIRST{/if}{$x}{/foreach}' , 'FIRSTonetwothree'       , 'Foreach #19 - Foreach FIRST item');
sluz_test('{foreach $array as $x}{$x}{if $__FOREACH_LAST}LAST{/if}{/foreach}'   , 'onetwothreeLAST'        , 'Foreach #20 - Foreach LAST item');
sluz_test('{foreach $array as $x}{$x}{$__FOREACH_INDEX}{/foreach}'              , 'one0two1three2'         , 'Foreach #21 - Foreach index');
sluz_test('{foreach $single as $x}{$__FOREACH_FIRST}{$__FOREACH_LAST}{/foreach}', '11'                     , 'Foreach #22 - Single element FIRST/LAST both true');
sluz_test('{foreach $cust as $k => $v}{$k}:{$v},{/foreach}'                     , 'first:Scott,last:Baker,', 'Foreach #23 - String keys');
sluz_test('{foreach $obj as $v}{$v}{/foreach}'                                  , '12'                     , 'Foreach #24 - Object source');
sluz_test('{foreach $obj as $k => $v}{$k}:{$v},{/foreach}'                      , 'a:1,b:2,'               , 'Foreach #25 - Object key/value source');
sluz_test('{foreach $cust as $k=>$v}{$k}:{$v},{/foreach}'                       , 'first:Scott,last:Baker,', 'Foreach #26 - No spaces around =>');
sluz_test('{foreach  $array  as  $num}{$num}{/foreach}'                         , 'onetwothree'            , 'Foreach #27 - Multiple spaces');
sluz_test('{foreach $cust  as  $k  =>  $v}{$k}:{$v},{/foreach}'                 , 'first:Scott,last:Baker,', 'Foreach #28 - Multiple spaces around =>');
sluz_test("{foreach\n\$array\nas\n\$num}{\$num}{/foreach}"                      , 'onetwothree'            , 'Foreach #29 - Newlines between parts');
sluz_test("{foreach\t\$array\tas\t\$num}{\$num}{/foreach}"                      , 'onetwothree'            , 'Foreach #30 - Tabs between parts');
sluz_test('{foreach $array as $num }{$num}{/foreach}'                           , 'onetwothree'            , 'Foreach #31 - Trailing space before close');

// {foreach} over an object only ever sees PUBLIC properties (item 41).
// A raw (array) cast used to expose private/protected values with
// NUL-mangled keys; the conversion now drops those entries.
$sluz->assign('wallet', new sluz_test_wallet());
$sluz->assign('fly'   , (object)['live' => 'x', 'dyn' => 'y']);

sluz_test('{foreach $wallet as $k => $v}{$k}={$v};{/foreach}'                 , 'name=public;visible=ok;', 'Foreach #32 - Object exposes only public properties');
sluz_test('{foreach $wallet as $v}[{$v}]{/foreach}'                           , '[public][ok]'           , 'Foreach #33 - Private/protected values never iterate');
sluz_test('{foreach $wallet as $v}{$v}{if $__FOREACH_LAST}LAST{/if}{/foreach}', 'publicokLAST'           , 'Foreach #34 - FOREACH_LAST counts public properties only');
sluz_test('{foreach $fly as $k => $v}{$k}{$v}{/foreach}'                      , 'livexdyny'              , 'Foreach #35 - stdClass public props still iterate');
sluz_test('{$wallet.name}:{$wallet.pin}'                                      , 'public:'                , 'Foreach #36 - Dot lookup ignores private property');

// Traversables (item 14): iterated via iterator_to_array(), keys preserved
function sluz_test_gen()  { yield 'a'; yield 'b'; }
function sluz_test_kgen() { yield 'k1' => 'x'; yield 'k2' => 'y'; }
$sluz->assign(['g' => sluz_test_gen(), 'kg' => sluz_test_kgen(), 'it' => new ArrayIterator(['p' => 1, 'q' => 2])]);

sluz_test('{foreach $g as $v}<{$v}>{/foreach}'           , '<a><b>'    , 'Foreach #37 - Generator values iterate');
sluz_test('{foreach $kg as $k => $v}{$k}={$v};{/foreach}', 'k1=x;k2=y;', 'Foreach #38 - Generator keys preserved');
sluz_test('{foreach $it as $k => $v}{$k}={$v};{/foreach}', 'p=1;q=2;'  , 'Foreach #39 - ArrayIterator keys preserved');

sluz_test('{$obj.a}:{$obj.b}', '1:2'        , 'Object #1 - Property lookup');
sluz_test('{$obj}'           , 'ERROR-18933', 'Object #2 - Direct object output rejected');

sluz_test('Scott'           , 'Scott'           , 'Plain text #1 - Static text');
sluz_test('<div>Scott</div>', '<div>Scott</div>', 'Plain text #2 - HTML');

// Don't parse blocks that have whitespacing
sluz_test(' {$first} ', ' Scott '    , 'Bad block #1 - Padding with whitespace');
sluz_test('{first}'   , 'ERROR-73467', 'Bad block #2 - {word}'); // Literal (no $)

sluz_test('{literal}{{/literal}'                  , '{'                  , 'Literal #1 - {');
sluz_test('{literal}}{/literal}'                  , '}'                  , 'Literal #2 - }');
sluz_test('{literal}{}{/literal}'                 , '{}'                 , 'Literal #3 - Literal + {}');
sluz_test('{literal}{foreach}{/literal}'          , '{foreach}'          , 'Literal #4 - {literal}');
sluz_test('{literal}{literal}{/literal}{/literal}', '{literal}{/literal}', 'Literal #5 - Meta literal');
sluz_test("{literal}\nfoo\n{/literal}"            , 'foo'                , 'Literal #6 - Standalone literal block strips line \\n');
sluz_test("x{literal}\nfoo\n{/literal}"           , "x\nfoo"             , 'Literal #7 - Inline literal (open) keeps \\n, close alone strips');
sluz_test("{literal}\nfoo\n{/literal}y"           , "foo\ny"             , 'Literal #8 - Inline literal (close) keeps \\n, open alone strips');
sluz_test(' { '                                   , ' { '                , 'Literal #9 - { with whitespace');
sluz_test('{}'                                    , '{}'                 , 'Literal #10 - Raw {}');
sluz_test('{literal}{literal}{/literal}'          , '{literal}'          , 'Literal #11 - Raw {literal}');
sluz_test('{literal}{literal}{/literal}x'         , '{literal}x'         , 'Literal #12 - Raw {literal}x');
sluz_test('x{literal}{literal}{/literal}'         , 'x{literal}'         , 'Literal #13 - Raw x{literal}');
sluz_test('x{literal}{literal}{/literal}x'        , 'x{literal}x'        , 'Literal #14 - Raw x{literal}x');

sluz_test("{\$x}{\$x}"                                   , '77'           , 'Whitespace input/output #1');
sluz_test("{\$x} {\$x}"                                  , '7 7'          , 'Whitespace input/output #2');
sluz_test("{\$x}\n{\$x}"                                 , "7\n7"         , 'Whitespace input/output #3');
sluz_test("{foreach \$y as \$x}\n{\$x}\n{/foreach}"      , "2\n4\n6\n"    , 'Whitespace input/output #4');
sluz_test("{if \$x}{\$x}{/if}"                           , "7"            , 'Whitespace input/output #5');
sluz_test("{if \$x}\n{\$x}\n{/if}"                       , "7\n"          , 'Whitespace input/output #6');
sluz_test("{foreach \$y as \$x}\n{\$x}\n{/foreach}\nlast", "2\n4\n6\nlast", 'Whitespace input/output #7');
sluz_test("{foreach \$y as \$x}{\$x}{/foreach}\nEND"     , "246\nEND"     , 'Whitespace input/output #8');

sluz_test('{* Comment *}'                , ''           , 'Comment #1 - With text');
sluz_test('{* ********* *}'              , ''           , 'Comment #2 - ******');
sluz_test('{**}'                         , ''           , 'Comment #3 - No whitespace');
sluz_test('{*{$array|count}*}'           , ''           , 'Comment #4 - Variable inside');
sluz_test('{* {* nested *} *}'           , ''           , 'Comment #5 - Nested');
sluz_test('{* {* {* nested *} *} *}'     , ''           , 'Comment #6 - Triple Nested');
sluz_test('{* unclosed comment'          , 'ERROR-45821', 'Comment #7 - Unclosed comment');
sluz_test("{* line1\nline2 *}"           , ''           , 'Comment #8 - Multi-line comment');
sluz_test("{* line1\n{\$first}\nline2 *}", ''           , 'Comment #9 - Multi-line comment with variable');
sluz_test("{* line1 *}\n{* line2 *}"     , ''           , 'Comment #10 - Two subsequent comment lines');
sluz_test("{* a *}{* b *}"               , ''           , 'Comment #11 - Adjacent comments no whitespace');
sluz_test("{* a *} {* b *}"              , ' '          , 'Comment #12 - Comments separated by a space');
sluz_test("a\n{* a *}\n{* b *}\nz"       , "a\nz"       , 'Comment #13 - Comments on a line do not output \n');

sluz_test("{include file='tpls/extra.stpl'}"                 , '/e1ab49cf/' , 'Include #1 - file=\'extra.stpl\'');
sluz_test("{include 'tpls/extra.stpl'}"                      , '/e1ab49cf/' , 'Include #2 - \'extra.stpl\'');
sluz_test('{include}'                                        , 'ERROR-73467', 'Include #3 - No payload');
sluz_test("{include file='tpls/extra.stpl' secret='eca4906'}", '/eca4906/'  , 'Include #4 - With variable');
sluz_test("{include file='tpls/nonexistent.stpl'}"           , 'ERROR-18485', 'Include #5 - File not found');
sluz_test('{include foo}'                                    , 'ERROR-68493', 'Include #6 - Malformed');
sluz_test('{include file="$tpl_path"}'                       , '/e1ab49cf/' , 'Include #7 - With variable file path');

// Include must not leak variables set inside the included template into the
// outer scope (save/restore of tpl_vars at sluz.class.php:1108/1125).
$sluz->assign('secret', 'OUTER');
sluz_test("{include file='tpls/extra.stpl' secret='INNER'}{\$secret}", '/(?s)INNER.*OUTER\'/', 'Include #8 - Var set inside include does not leak to outer scope');
$sluz->assign('secret', '');

// Include path safety: null bytes crash PHP filesystem functions, so they
// are rejected in every mode; circular includes are a crash, not a policy.
sluz_test("{include file='tpls/extra.stpl\0'}", 'ERROR-52893', 'Include #9 - Null byte in filename rejected in default mode');
sluz_test("{include file='tpls/loop.stpl'}"    , 'LOOP-ERROR-52894', 'Include #10 - Circular include rejected in default mode');

// setTemplateRoot(): when set, the root is a Smarty-style base dir —
// relative names resolve against it — AND a fence: nothing outside it
// can be read. Enforced in BOTH modes (calling it is opt-in).
$rooted = new sluz();
$rooted->in_unit_test = true;
$rooted->setTemplateRoot('tpls');

sluz_test("{include file='extra.stpl'}"     , '/e1ab49cf/' , 'Include Root #1 - Relative name resolves against the root', $rooted);
sluz_test("{include file='tpls/extra.stpl'}", 'ERROR-18485', 'Include Root #2 - CWD-relative names no longer apply with a root set', $rooted);
sluz_test("{include file='../tests.php'}"   , 'ERROR-52893', 'Include Root #3 - Traversal out of the root rejected', $rooted);
sluz_test("{include file='/etc/hostname'}"  , 'ERROR-52893', 'Include Root #4 - Absolute path rejected with a root set', $rooted);

// setTemplateRoot() must reject invalid arguments (throws, not error_out)
$root_cases = ['/nonexistent/dir/xyz', 'tests.php', ''];
$root_idx = 4; // Include Root #4 was the last named test above
foreach ($root_cases as $bad_root) {
	$root_idx++;
	$rname = "Include Root #$root_idx - setTemplateRoot rejects " . var_export($bad_root, true);
	if (!empty($filter) && !preg_match("/$filter/i", $rname)) { continue; }
	try {
		$rooted->setTemplateRoot($bad_root);
		$ok = false;
	} catch (\InvalidArgumentException $e) {
		$ok = true;
	}
	$lead = "Test '$rname' ";
	$pad  = str_repeat(" ", 80 - (strlen($lead)));
	if ($ok) {
		$pass_count++;
		$test_output[] = [$rname, 0];
		if ($is_cli && !$simple) { print "$lead $pad$ok_str\n"; }
	} else {
		$fail_count++;
		$test_output[] = [$rname, "expected InvalidArgumentException"];
		if ($is_cli) { print "$lead $pad$fail_str\n"; }
	}
	// The root is unchanged on throw, so unit_tests/tpls remains active here.
}

sluz_test(['{$a}{$b}{$c}']                                                     , 3, 'Get blocks #1 - Basic variables');
sluz_test(['{if $a}{$a}{/if}']                                                 , 1, 'Get blocks #2 - Basic variables');
sluz_test(['Jason{$a}Baker{$b}']                                               , 4, 'Get blocks #3 - Basic variables');
sluz_test(['function(foo) { $i = 10; }']                                       , 1, 'Get blocks #4 - javascript function');
sluz_test(['{* Comment *}ABC{* Comment *}']                                    , 1, 'Get blocks #5 - Comments');
sluz_test(['   {$x}   ']                                                       , 3, 'Get blocks #6 - Whitespace around variable');
sluz_test(['{foreach $arr as $i => $x}{if $x.1}{$x.1}{/if}{/foreach}']         , 1, 'Get blocks #7 - Lots of brackets');
sluz_test(['{*{$first}*}']                                                     , 0, 'Get blocks #8 - Comment with variable');
sluz_test(['{*{$first} {$last}*}']                                             , 0, 'Get blocks #9 - Comments with variables');
sluz_test([' {* {$foo} *} ']                                                   , 2, 'Get blocks #10 - Comments with variables and whitespace');
sluz_test(['{foreach $array as $i}{foreach $array as $i}x{/foreach}{/foreach}'], 1, 'Get blocks #11 - Nested foreach');
sluz_test(["{\$foo}\n{\$bar}"]                                                 , 3, 'Get blocks #12 - Only whitespace block');
sluz_test(["{\$foo}\n\n{\$bar}"]                                               , 3, 'Get blocks #13 - Double whitespace block');
sluz_test(['{* Comment *}']                                                    , 0, 'Get blocks #14 - Only comments');
sluz_test(['x{literal}{literal}{/literal}x']                                   , 3, 'Get blocks #15 - Literal x{literal}x');
sluz_test(['{literal}{literal}{/literal}']                                     , 1, 'Get blocks #16 - Literal {literal}');
sluz_test(['{literal}{literal}{/literal}x']                                    , 2, 'Get blocks #17 - Literal {literal}x');

//////////////////////////////////////////////////////////////////////////////////////////
// Fetch tests
//////////////////////////////////////////////////////////////////////////////////////////

sluz_fetch_test(["tpls/extra.stpl"], "/extra.stpl/s"    , "Fetch #1 - Simple fetch");
sluz_fetch_test(["tpls/nonexistent.stpl"], "/ERROR-42280/", "Fetch #2 - Missing template file");
sluz_fetch_test(["tpls/child.stpl" , "tpls/parent.stpl"], "/0fd197af.*21c1a4c5/s", "Parent/Child #1 - Fetch with two params");

// Set and then reset the parent tpl
$x = $sluz->parent_tpl("tpls/parent.stpl");
sluz_fetch_test(["tpls/child.stpl"], "/0fd197af.*21c1a4c5/s", "Parent/Child #2 - Fetch with preset parent");
$sluz->parent_tpl = "";

// Inline/simple mode: the calling PHP file has a __halt_compiler() section
$inline_sluz = new sluz();
$inline_sluz->in_unit_test = true;
$inline_sluz->enable_simple_mode(__DIR__ . "/inline_fixture.php");
$inline_sluz->assign('name', 'Inline');

$saved_sluz = $sluz;
$sluz       = $inline_sluz;
sluz_fetch_test([SLUZ_INLINE], "/INLINE-SECTION-OK Inline/", "Inline #1 - SLUZ_INLINE returns halt_compiler section");
sluz_fetch_test([], "/INLINE-SECTION-OK Inline/", "Inline #2 - Simple default uses inline section");
sluz_fetch_test(["tpls/extra.stpl"], "/extra.stpl/s", "Inline #3 - Explicit file wins over inline section");
$sluz = $saved_sluz;

// Explicit SLUZ_INLINE with no inline section (PHP file missing) reports error 78135
$noinline_sluz = new sluz();
$noinline_sluz->in_unit_test = true;
$noinline_sluz->enable_simple_mode(__DIR__ . "/no_such_inline_file.php");
$sluz = $noinline_sluz;
sluz_fetch_test([SLUZ_INLINE], "/^ERROR-78135$/", "Inline #4 - SLUZ_INLINE with no inline section reports ERROR-78135");
$sluz = $saved_sluz;
ob_start();
unset($noinline_sluz);
ob_end_clean();

// Simple mode with no inline section: no-arg fetch() loads the guessed tpls/[name].stpl
$guess_sluz = new sluz();
$guess_sluz->in_unit_test = true;
$guess_sluz->enable_simple_mode(__DIR__ . "/tests.php");

$sluz = $guess_sluz;
sluz_fetch_test([], "/<!doctype html>/", "Inline #5 - Simple default without inline section uses guessed tpl");
$sluz = $saved_sluz;

// A filter can skip the fetch() calls above, leaving these simple-mode instances to
// auto-print on destruct. Discard that output so filtered runs stay clean.
ob_start();
unset($inline_sluz, $guess_sluz);
ob_end_clean();

//////////////////////////////////////////////////////////////////////////////////////////
// Inline mode edge cases. Each case uses its own instance, so the shared $sluz is untouched.
// Every instance calls fetch() in the same expression, so it never auto-prints on destruct.
//////////////////////////////////////////////////////////////////////////////////////////

function inline_instance($fixture) {
	$s = new sluz();
	$s->in_unit_test = true;
	$s->enable_simple_mode(__DIR__ . "/$fixture");
	$s->assign(['name' => 'N', 'y' => [1, 2], 'debug' => 1]);
	return $s;
}

// Marker detection
sluz_output_test(inline_instance('inline_upper_fixture.php')->fetch(SLUZ_INLINE), '/UPPER-OK N/', 'Inline #6 - Upper-case __HALT_COMPILER marker is accepted');
sluz_output_test(inline_instance('inline_space_fixture.php')->fetch(SLUZ_INLINE), '/SPACE-LOADS/', 'Inline #7 - Spaces inside marker parentheses are accepted');
sluz_output_test(inline_instance('inline_empty_fixture.php')->fetch(SLUZ_INLINE), '/^$/', 'Inline #8 - Marker at end of file gives an empty inline section');
sluz_output_test(inline_instance('inline_comment_fixture.php')->fetch(SLUZ_INLINE), '/^\s*REAL-SECTION$/', 'Inline #9 - Marker text in a comment or string is ignored');

// Cache behavior
$ie_cache  = inline_instance('inline_fixture.php');
$ie_first  = $ie_cache->fetch(SLUZ_INLINE);
$ie_second = $ie_cache->fetch(SLUZ_INLINE);
sluz_output_test($ie_first === $ie_second ? 'SAME' : 'DIFF', '/^SAME$/', 'Inline #10 - Repeated fetch(SLUZ_INLINE) returns the same content');

$ie_switch = inline_instance('inline_fixture.php');
$ie_a      = $ie_switch->fetch(SLUZ_INLINE);
$ie_switch->enable_simple_mode(__DIR__ . '/inline_upper_fixture.php');
$ie_b      = $ie_switch->fetch(SLUZ_INLINE);
sluz_output_test("$ie_a|$ie_b", '/INLINE-SECTION-OK N\s*\|\s*UPPER-OK N/', 'Inline #11 - enable_simple_mode() on new file reloads inline section');

// Known limitation: the section is cached per instance, so a file edited on disk after the
// first read still returns the old text on that instance. A new instance sees the change.
$ie_tmp = tempnam(sys_get_temp_dir(), 'sluz');
$ie_marker = "__halt_compiler();";
file_put_contents($ie_tmp, "<?php\n$ie_marker\nVERSION-ONE");
$ie_disk = new sluz();
$ie_disk->in_unit_test = true;
$ie_disk->enable_simple_mode($ie_tmp);
$ie_v1 = $ie_disk->fetch(SLUZ_INLINE);
file_put_contents($ie_tmp, "<?php\n$ie_marker\nVERSION-TWO");
$ie_v1_again = $ie_disk->fetch(SLUZ_INLINE);
$ie_fresh = new sluz();
$ie_fresh->in_unit_test = true;
$ie_fresh->enable_simple_mode($ie_tmp);
$ie_fresh_out = $ie_fresh->fetch(SLUZ_INLINE);
unlink($ie_tmp);
sluz_output_test("$ie_v1|$ie_v1_again|$ie_fresh_out", '/VERSION-ONE\s*\|\s*VERSION-ONE\s*\|\s*VERSION-TWO/', 'Inline #12 - Section cached per instance, ignores on-disk edits');

// Parent/child
sluz_output_test(inline_instance('inline_parent_fixture.php')->fetch('tpls/child.stpl', SLUZ_INLINE), '/<h1>inline-header<\/h1>child\.stpl: 21c1a4c5.*<h1>inline-footer<\/h1>/s', 'Inline #13 - Inline parent includes a file child');
sluz_output_test(inline_instance('inline_fixture.php')->fetch(SLUZ_INLINE, 'tpls/parent.stpl'), '/ERROR-18485/', 'Inline #14 - Inline child in file parent gives ERROR-18485 (limitation)');

// Section content: custom delimiters, blocks, and errors
$ie_delim = inline_instance('inline_delim_fixture.php');
$ie_delim->set_delimiters('[', ']');
sluz_output_test($ie_delim->fetch(SLUZ_INLINE), '/ALT N \{\$name\}/', 'Inline #15 - Custom delimiters apply to the inline section');
sluz_output_test(inline_instance('inline_blocks_fixture.php')->fetch(SLUZ_INLINE), '/\[1\]\[2\]ON/', 'Inline #16 - foreach and if blocks render in the inline section');
sluz_output_test(inline_instance('inline_blocks_fixture.php')->fetch(SLUZ_INLINE), "/Unknown escape type 'bogus' #65491/", 'Inline #17 - Modifier error inside the inline section is reported');

// Line numbers are relative to the template text (for an inline section, the text after the
// marker). The inline section and the file hold the same text, so both must report line 4.
// Needs a subprocess (error output calls exit()).
if (function_exists('shell_exec')) {
	$ie_php   = (PHP_SAPI === 'cli') ? PHP_BINARY : 'php';
	$ie_probe = __DIR__ . '/line_probe.php';
	$ie_run   = function ($file, $target) use ($ie_php, $ie_probe) {
		return shell_exec(escapeshellarg($ie_php) . ' ' . escapeshellarg($ie_probe) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($target) . ' 2>&1') ?? '';
	};
	$ie_line_of = function ($out) {
		return preg_match('/on line #(\d+)/', $out, $m) ? $m[1] : 'none';
	};
	$ie_inline_out = $ie_run(__DIR__ . '/inline_lines_fixture.php', 'inline');
	$ie_file_out   = $ie_run(__DIR__ . '/inline_lines_fixture.php', __DIR__ . '/tpls/lines.stpl');
	sluz_output_test('inline=' . $ie_line_of($ie_inline_out) . ' file=' . $ie_line_of($ie_file_out), '/^inline=4 file=4$/', 'Inline #18 - Inline error line matches the same text in a file');
} else {
	print "Inline #18 skipped: shell_exec() is not available\n";
}

//////////////////////////////////////////////////////////////////////////////////////////
// Simple mode tests (destructor auto-print and the global sluz() function)
//////////////////////////////////////////////////////////////////////////////////////////

// Destructor auto-prints the template when fetch() was never called
$dtor = new sluz();
$dtor->in_unit_test = true;
$dtor->enable_simple_mode(__DIR__ . "/inline_fixture.php");
$dtor->assign('name', 'Dtor');
ob_start();
unset($dtor);
$printed = ob_get_clean();
sluz_output_test($printed, "/INLINE-SECTION-OK Dtor/", "Simple #1 - Destructor auto-prints when fetch not called");

// Destructor stays silent once fetch() has been called; fetch() itself must not print
$dtor = new sluz();
$dtor->in_unit_test = true;
$dtor->enable_simple_mode(__DIR__ . "/inline_fixture.php");
$dtor->assign('name', 'Dtor');
ob_start();
$fetched = $dtor->fetch();
$fetch_printed = ob_get_clean();
ob_start();
unset($dtor);
$printed = ob_get_clean();
sluz_output_test($fetch_printed . $printed, "/^$/", "Simple #2 - fetch() and destructor print nothing after explicit fetch()");

// fetch() returns the rendered template in simple mode
sluz_output_test($fetched, "/INLINE-SECTION-OK Dtor/", "Simple #3 - fetch() returns rendered template in simple mode");

// Non-simple instances never auto-print on destruct
$plain = new sluz();
$plain->in_unit_test = true;
$plain->assign('name', 'Plain');
ob_start();
unset($plain);
$printed = ob_get_clean();
sluz_output_test($printed, "/^$/", "Simple #4 - Non-simple instance does not auto-print");

// Simple mode with a missing guessed template reports the error on auto-print
$missing = new sluz();
$missing->in_unit_test = true;
$missing->enable_simple_mode(__DIR__ . "/no_such_script.php");
ob_start();
unset($missing);
$printed = ob_get_clean();
sluz_output_test($printed, "/ERROR-42280/", "Simple #5 - Missing guessed template reports error on auto-print");

// Global sluz() function: run in a subprocess (singleton is static, auto-prints on shutdown)
// PHP_BINARY is php-cgi when the suite runs under a web server, and that emits CGI headers,
// so the subprocess always uses the CLI binary. shell_exec may be disabled by php.ini.
$fixture     = __DIR__ . "/simple_fixture.php";
$php_cli     = (PHP_SAPI === 'cli') ? PHP_BINARY : 'php';
$fixture_out = function_exists('shell_exec')
	? (shell_exec(escapeshellarg($php_cli) . " " . escapeshellarg($fixture) . " 2>&1") ?? "")
	: null;

if ($fixture_out === null) {
	// Cannot run the subprocess here, so these tests are skipped rather than failed
	print "Simple #6-#9 skipped: shell_exec() is not available\n";
} else {
	sluz_output_test($fixture_out, "/^SAME\n/", "Simple #6 - Global sluz() returns the same singleton on each call");
	sluz_output_test($fixture_out, "/Hello World, count 3/", "Simple #7 - Global sluz() assigns and auto-prints inline template");
	sluz_output_test((string) substr_count($fixture_out, "Hello World"), "/^1$/", "Simple #8 - Global sluz() auto-prints exactly once");
	sluz_output_test($fixture_out, "/^(?!.*(Warning|Notice|Deprecated))/s", "Simple #9 - Global sluz() emits no PHP diagnostics");
}

//////////////////////////////////////////////////////////////////////////////////////////
// Alternate delimiter tests ([ / ])
//////////////////////////////////////////////////////////////////////////////////////////

$sluz->set_delimiters('[', ']');

sluz_test('[$first]'                                , 'Scott'       , 'AltDelim #1 - Basic variable');
sluz_test('[$animal|strtoupper]'                    , 'KITTEN'      , 'AltDelim #2 - Modifier');
sluz_test('[$word|strtolower|ucfirst]'              , 'Crazy'       , 'AltDelim #3 - Modifier chaining');
sluz_test('[if $debug]DEBUG[/if]'                   , 'DEBUG'       , 'AltDelim #4 - If block');
sluz_test('[if !$debug]NOPE[else]YES[/if]'          , 'YES'         , 'AltDelim #5 - If/else');
sluz_test('[foreach $array as $i][$i][/foreach]'    , 'onetwothree' , 'AltDelim #6 - Foreach');
sluz_test('[* comment *]'                           , ''            , 'AltDelim #7 - Comment');
sluz_test('[literal]{$first}[/literal]'             , '{$first}'    , 'AltDelim #8 - Literal');
sluz_test(['[$a][$b][$c]']                          , 3             , 'AltDelim #9 - Block counting');
sluz_test('[$first'                                 , 'ERROR-45821' , 'AltDelim #10 - Unclosed tag');

// Restore default delimiters
$sluz->set_delimiters('{', '}');

sluz_test('{$first}', 'Scott', 'AltDelim #11 - Default delimiters restored');

//////////////////////////////////////////////////////////////////////////////////////////
// Multi-character delimiter tests (<< / >>)
//////////////////////////////////////////////////////////////////////////////////////////

$sluz->set_delimiters('<<', '>>');

sluz_test('<<$first>>'                                             , 'Scott'            , 'MultiDelim #1 - Basic variable');
sluz_test('<<$animal|strtoupper>>'                                 , 'KITTEN'           , 'MultiDelim #2 - Modifier');
sluz_test('<<if $debug>>DEBUG<</if>>'                              , 'DEBUG'            , 'MultiDelim #3 - If block');
sluz_test('<<if !$debug>>NOPE<<elseif $debug>>YES<<else>>NO<</if>>', 'YES'              , 'MultiDelim #4 - If/elseif/else');
sluz_test('<<foreach $array as $i>><<$i>><</foreach>>'             , 'onetwothree'      , 'MultiDelim #5 - Foreach');
sluz_test('<<* comment *>>'                                        , ''                 , 'MultiDelim #6 - Comment');
sluz_test('<<literal>>{$first}<</literal>>'                        , '{$first}'         , 'MultiDelim #7 - Literal');
sluz_test(['<<$a>><<$b>><<$c>>']                                   , 3                  , 'MultiDelim #8 - Block counting');
sluz_test('<<$first>><<$first>>'                                   , 'ScottScott'       , 'MultiDelim #9 - Adjacent blocks');
sluz_test('1 < 2 { x } <<$first>>'                                 , '1 < 2 { x } Scott', 'MultiDelim #10 - Single-char text is not a delimiter');
sluz_test('<<$first'                                               , 'ERROR-45821'      , 'MultiDelim #11 - Unclosed tag');

// Restore default delimiters
$sluz->set_delimiters('{', '}');
sluz_test('{$first}', 'Scott', 'MultiDelim #12 - Default delimiters restored');

$sluz->set_delimiters('{%', '%}');

sluz_test('{%$first%}'                                  , 'Scott'       , 'MultiDelim #13 - Basic variable with {% %}');
sluz_test('{%$animal|strtoupper%}'                      , 'KITTEN'      , 'MultiDelim #14 - Modifier with {% %}');
sluz_test('{%if $debug%}DEBUG{%/if%}'                   , 'DEBUG'       , 'MultiDelim #15 - If block with {% %}');
sluz_test('{%if !$debug%}NOPE{%else%}YES{%/if%}'        , 'YES'         , 'MultiDelim #16 - If/else with {% %}');
sluz_test('{%foreach $array as $i%}{%$i%}{%/foreach%}'  , 'onetwothree' , 'MultiDelim #17 - Foreach with {% %}');
sluz_test('{%* comment *%}'                             , ''            , 'MultiDelim #18 - Comment with {% %}');
sluz_test('{%literal%}{%$first%}{%/literal%}'           , '{%$first%}'  , 'MultiDelim #19 - Literal with {% %}');
sluz_test('{$first}'                                    , '{$first}'    , 'MultiDelim #20 - Default-style braces are plain text under {% %}');
sluz_test('{%$first%} {$first}'                         , 'Scott {$first}', 'MultiDelim #21 - Mixed: block plus plain braces');
sluz_test('{%$first'                                    , 'ERROR-45821' , 'MultiDelim #22 - Unclosed tag with {% %}');

// Restore default delimiters
$sluz->set_delimiters('{', '}');

sluz_test('{$first}', 'Scott', 'MultiDelim #23 - Default delimiters restored after {% %}');

// set_delimiters() must reject invalid arguments (throws, not error_out).
// Unsafe characters: alphanumeric/'_' (matched in prose by the scanner),
// whitespace/control (every word boundary is a block edge), and reserved
// sluz syntax ('*' comments, '$' variables, quotes/backslash literals,
// '/' close tags, '|' and ':' modifier separators, parentheses).
$delim_cases = [
	['', '}'], ['{', '{'],             // empty, identical
	['a', 'b'], ['1', '}'], ['_', '}'], [' ', '}'], ["\t", '}'],
	['$', '}'], ['{', '$'], ['*', '}'], ['{', '*'],
	['/', '}'], ['{', '/'], ["'", '}'], ['{', '"'], ['\\', '}'],
	['{', '|'], ['{', ':'], ['(', ')'],
	['<<', '<<'], ['<$', '>>'], ['<<', '>a'],   // identical; unsafe char inside multi-char
];
$delim_idx = 11; // AltDelim #11 was the last named test above
foreach ($delim_cases as $args) {
	$delim_idx++;
	$dname = "AltDelim #$delim_idx - " . delim_label($args[0]) . ', ' . delim_label($args[1]) . ' is rejected by set_delimiters';
	if (!empty($filter) && !preg_match("/$filter/i", $dname)) { continue; }
	try {
		$sluz->set_delimiters($args[0], $args[1]);
		$ok = false;
	} catch (\InvalidArgumentException $e) {
		$ok = true;
	}
	$lead = "Test '$dname' ";
	$pad  = str_repeat(" ", 80 - (strlen($lead)));
	if ($ok) {
		$pass_count++;
		$test_output[] = [$dname, 0];
		if ($is_cli && !$simple) { print "$lead $pad$ok_str\n"; }
	} else {
		$fail_count++;
		$test_output[] = [$dname, "expected InvalidArgumentException"];
		if ($is_cli) { print "$lead $pad$fail_str\n"; }
	}
	// Delimiters are unchanged on throw, so '{'/'}' remains active here.
}

// Non-string arguments must also throw InvalidArgumentException (not a
// TypeError, and not a strlen(null) deprecation — the suite's global
// error handler would record that as a diagnostic failure).
$delim_type_cases = [
	[null, '}', 'null, "}"'], ['{', null, '"{", null'],
	[1, 2, '1, 2'], [[], '}', 'array, "}"'],
];
foreach ($delim_type_cases as [$dl, $dr, $dlabel]) {
	$delim_idx++;
	$dname = "AltDelim #$delim_idx - $dlabel is rejected by set_delimiters";
	if (!empty($filter) && !preg_match("/$filter/i", $dname)) { continue; }
	try {
		$sluz->set_delimiters($dl, $dr);
		$ok = false;
	} catch (\InvalidArgumentException $e) {
		$ok = true;
	}
	$lead = "Test '$dname' ";
	$pad  = str_repeat(" ", 80 - (strlen($lead)));
	if ($ok) {
		$pass_count++;
		$test_output[] = [$dname, 0];
		if ($is_cli && !$simple) { print "$lead $pad$ok_str\n"; }
	} else {
		$fail_count++;
		$test_output[] = [$dname, "expected InvalidArgumentException"];
		if ($is_cli) { print "$lead $pad$fail_str\n"; }
	}
}

// set_delimiters() returns $this so calls can be chained like the other setters
$delim_idx++;
$dname = "AltDelim #$delim_idx - set_delimiters returns \$this for chaining";
if (empty($filter) || preg_match("/$filter/i", $dname)) {
	$chain_sluz = new sluz;
	$chain_sluz->in_unit_test = true;
	$chain_sluz->assign('first', 'Scott');
	$ret        = $chain_sluz->set_delimiters('[', ']');
	$chain_ok   = ($ret === $chain_sluz)
		&& $chain_sluz->set_delimiters('{', '}')->parse_string('{$first}') === 'Scott';
	$lead = "Test '$dname' ";
	$pad  = str_repeat(" ", 80 - (strlen($lead)));
	if ($chain_ok) {
		$pass_count++;
		$test_output[] = [$dname, 0];
		if ($is_cli && !$simple) { print "$lead $pad$ok_str\n"; }
	} else {
		$fail_count++;
		$test_output[] = [$dname, "expected set_delimiters() to return the same instance and render"];
		if ($is_cli) { print "$lead $pad$fail_str\n"; }
	}
}

// All the rejected calls above must have left the default '{'/'}' delimiters in place
$delim_idx++;
sluz_test('{$first}', 'Scott', "AltDelim #$delim_idx - Delimiters unchanged after rejected calls");

//////////////////////////////////////////////////////////////////////////////////////////

$total = $pass_count + $fail_count;

if ($is_cli) {
	print "\n";

	printf("Tests run on PHP %s\n", phpversion());
	if ($total === 0) {
		print $red . "Warning:$reset no tests were run?\n";
		exit(3);
	} elseif ($fail_count === 0) {
		$msg = sprintf("All %d tests passed successfully", $total);
		print $msg . str_repeat(" ", 81 - strlen($msg)) . $ok_str . "\n";
		exit(0);
	} else {
		$msg = sprintf("%d tests failed (%.1f%% failure rate)", $fail_count, ($fail_count / $total) * 100);
		print $msg . str_repeat(" ", 81 - strlen($msg)) . $fail_str . "\n";
		exit(1);
	}
} else {
	$sluz->assign("fail_count", $fail_count);
	$sluz->assign("pass_count", $pass_count);
	$sluz->assign("total", $total);

	// In simple mode, keep only failed rows. Passes are stored as [name, 0];
	// failures store a message string in index 1.
	if ($html_simple) {
		$is_failure  = function ($row) { return $row[1] !== 0; };
		$test_output = array_values(array_filter($test_output, $is_failure));
	}

	// If the first word of this test, and the last test are NOT
	// the same it's a new section.
	$last = "";
	foreach ($test_output as &$x) {
		$words = preg_split("/ /", $x[0], 2);
		$word  = $words[0] ?? "";

		if ($last && $word != $last) {
			$x['new'] = 1;
		} else {
			$x['new'] = 0;
		}

		$last = $word;
	}

	$sluz->assign("tests", $test_output);
	$sluz->tpl_file = "tpls/tests.stpl";
	print $sluz->fetch("tpls/tests.stpl");
}

////////////////////////////////////////////////////////

// If PHP emitted any diagnostics during the test, turn the result into a failure
function php_diag_apply(&$out) {
	global $php_diags, $pass_count, $fail_count, $test_output, $fail_str, $is_cli, $simple;

	if (!$php_diags) { return; }

	$msg       = implode("; ", $php_diags);
	$last      = count($test_output) - 1;
	$name      = $test_output[$last][0];
	$php_diags = [];

	if ($test_output[$last][1] === 0) {
		// Was a pass, now a failure
		$pass_count--;
		$fail_count++;

		$test_output[$last][1] = htmlspecialchars($msg);

		if ($is_cli) {
			$out = preg_replace("/\\[.*\n$/s", "", $out);
			if ($simple) {
				$lead = "Test '$name' ";
			} else {
				$lead = $out;
			}

			$out = $lead . $fail_str . "\n";
		}
	} else {
		$test_output[$last][1] .= "<br />" . htmlspecialchars($msg);
	}

	if ($is_cli) { $out .= "  * $msg\n"; }
}

function sluz_fetch_test($files, $pattern, $test_name) {
	global $sluz;
	global $pass_count;
	global $fail_count;
	global $test_output;
	global $filter;
	global $is_cli;
	global $ok_str;
	global $fail_str;
	global $simple;

	if (!empty($filter) && !preg_match("/$filter/i", $test_name)) { return; }

	////////////////////////////////////////

	$lead = "Test '$test_name' ";
	$pad  = str_repeat(" ", 80 - (strlen($lead)));

	$out = "";
	if ($is_cli) {
		$out = "$lead $pad";
	}

	////////////////////////////////////////

	$child  = $files[0] ?? "";
	$parent = $files[1] ?? null;

	global $php_diags;
	$php_diags = [];
	$str = $sluz->fetch($child, $parent);

	if (preg_match($pattern, $str)) {
		$pass_count++;
		$test_output[] = [$test_name,0];
		if ($is_cli) {
			$out .= $ok_str . "\n";
		}
		if ($simple) { $out = ''; }
	} else {
		if ($is_cli) {
			$out .= $fail_str . "\n";
		}
		if ($simple) { $out = ''; }
		$fail_count++;
		$test_output[] = [$test_name, "Expected $pattern"];
	}

	php_diag_apply($out);
	print $out;
}

function sluz_test($input, $expected, $test_name, $sluz_obj = null) {
	global $sluz;
	global $pass_count;
	global $fail_count;
	global $ok_str;
	global $fail_str;
	global $filter;
	global $is_cli;
	global $test_output;
	global $simple;

	if (!empty($filter) && !preg_match("/$filter/i", $test_name)) { return; }

	// When a sluz instance is passed as the 4th arg (e.g. the safe-mode
	// tests), render through it instead of the shared global instance.
	$render = $sluz_obj ?: $sluz;

	global $php_diags;
	$php_diags = [];
	if (is_array($input)) {
		$res  = $render->get_blocks($input[0]);
		$html = count($res);
	} else {
		$html = $render->parse_string($input);
	}

	$lead = "Test '$test_name' ";
	$pad  = str_repeat(" ", 80 - (strlen($lead)));

	$out = "";
	if ($is_cli) {
		$out = "$lead $pad";
	}

	$is_regexp = preg_match("|^/(.+?)/$|", $expected ?? "");
	$html      = var_export($html, true);

	if (!$is_regexp) { $expected = var_export($expected, true); }

	// Make the \n in the unit tests visible
	$expected = preg_replace("/\n/", "\\n", $expected);
	$html     = preg_replace("/\n/", "\\n", $html);

	if ($is_regexp && preg_match($expected, $html)) {
		if ($is_cli) {
			$out .= $ok_str . "\n";
		}
		if ($simple) { $out = ''; }
		$test_output[] = [$test_name,0];
		$pass_count++;
	} elseif ($is_regexp && !preg_match($expected, $html)) {
		$d = debug_backtrace();
		$file = $d[0]['file'];
		$line = $d[0]['line'];

		if ($is_cli) {
			$out .= $fail_str . "\n";
			$out .= "  * Expected $expected but got $html (from: $file #$line)\n";
		}

		$test_output[] = [$test_name,"Expected <code>$expected</code> but got <code>$html</code><br />(from: $file #$line)"];

		$fail_count++;
	} elseif ($html === $expected) {
		if ($is_cli) {
			$out .= $ok_str . "\n";
		}
		if ($simple) { $out = ''; }
		$test_output[] = [$test_name,0];

		$pass_count++;
	} else {
		$d = debug_backtrace();
		$file = $d[0]['file'];
		$line = $d[0]['line'];

		if ($is_cli) {
			$out .= $fail_str . "\n";
			$out .= "  * Expected $expected but got $html (from: $file #$line)\n";
		}

		$test_output[] = [$test_name,"Expected <code>$expected</code> but got <code>$html</code><br />(from: $file #$line)"];

		$fail_count++;
	}

	php_diag_apply($out);
	print $out;
}

// Test helper for auto-escape: uses a dedicated sluz instance with setEscapeHtml(true)
function sluz_auto_escape_test($input, $expected, $test_name) {
	global $ae;
	global $pass_count;
	global $fail_count;
	global $ok_str;
	global $fail_str;
	global $filter;
	global $is_cli;
	global $test_output;
	global $simple;

	if (!empty($filter) && !preg_match("/$filter/i", $test_name)) { return; }

	global $php_diags;
	$php_diags = [];
	$html = $ae->parse_string($input);

	$lead = "Test '$test_name' ";
	$pad  = str_repeat(" ", 80 - (strlen($lead)));

	$out = "";
	if ($is_cli) {
		$out = "$lead $pad";
	}

	$is_regexp = preg_match("|^/(.+?)/$|", $expected ?? "");
	$html      = var_export($html, true);

	if (!$is_regexp) { $expected = var_export($expected, true); }

	$expected = preg_replace("/\n/", "\\n", $expected);
	$html     = preg_replace("/\n/", "\\n", $html);

	if ($is_regexp && preg_match($expected, $html)) {
		if ($is_cli) { $out .= $ok_str . "\n"; }
		if ($simple) { $out = ''; }
		$test_output[] = [$test_name,0];
		$pass_count++;
	} elseif ($is_regexp && !preg_match($expected, $html)) {
		$d    = debug_backtrace();
		$file = $d[0]['file'];
		$line = $d[0]['line'];
		if ($is_cli) {
			$out .= $fail_str . "\n";
			$out .= "  * Expected $expected but got $html (from: $file #$line)\n";
		}
		$test_output[] = [$test_name,"Expected <code>$expected</code> but got <code>$html</code><br />(from: $file #$line)"];
		$fail_count++;
	} elseif ($html === $expected) {
		if ($is_cli) { $out .= $ok_str . "\n"; }
		if ($simple) { $out = ''; }
		$test_output[] = [$test_name,0];
		$pass_count++;
	} else {
		$d    = debug_backtrace();
		$file = $d[0]['file'];
		$line = $d[0]['line'];
		if ($is_cli) {
			$out .= $fail_str . "\n";
			$out .= "  * Expected $expected but got $html (from: $file #$line)\n";
		}
		$test_output[] = [$test_name,"Expected <code>$expected</code> but got <code>$html</code><br />(from: $file #$line)"];
		$fail_count++;
	}

	php_diag_apply($out);
	print $out;
}

// Test helper for output captured from simple mode (auto-print on destruct, or a subprocess).
// The pattern is matched with preg_match() directly, so flags like /s are supported.
function sluz_output_test($str, $pattern, $test_name) {
	global $pass_count;
	global $fail_count;
	global $ok_str;
	global $fail_str;
	global $filter;
	global $is_cli;
	global $test_output;
	global $simple;

	if (!empty($filter) && !preg_match("/$filter/i", $test_name)) { return; }

	$lead = "Test '$test_name' ";
	$pad  = str_repeat(" ", max(1, 80 - (strlen($lead))));

	$out = "";
	if ($is_cli) {
		$out = "$lead $pad";
	}

	global $php_diags;
	if (preg_match($pattern, $str)) {
		$pass_count++;
		$test_output[] = [$test_name,0];
		if ($is_cli) {
			$out .= $ok_str . "\n";
		}
		if ($simple) { $out = ''; }
	} else {
		if ($is_cli) {
			$out .= $fail_str . "\n";
			$out .= "  * Expected $pattern but got " . var_export($str, true) . "\n";
		}
		if ($simple) { $out = ''; }
		$fail_count++;
		$test_output[] = [$test_name, "Expected <code>$pattern</code> but got <code>" . htmlspecialchars(var_export($str, true)) . "</code>"];
	}

	php_diag_apply($out);
	print $out;
}

// Fixture for the {foreach} object-visibility tests (Foreach #32-#34):
// private and protected members must never reach template iteration.
class sluz_test_wallet {
	public    $name    = 'public';
	private   $pin     = '4321';
	protected $balance = '999999';
	public    $visible = 'ok';
}

// Show a delimiter argument with control characters as visible escapes (tab -> \t)
function delim_label($value) {
	return '"' . addcslashes((string) $value, "\0..\37\177\"\\") . '"';
}

// This is just to test user functions/modifiers
function truncate($str, int $len) {
	$ret = substr($str, 0, $len);
	return $ret;
}

// Join an array with commas or custom separator
function join_comma(array $arr, string $separator = ", ") {
	return join($separator, $arr);
}

function hello_world() {
	return "Hello world";
}

function return_false() {
	return false;
}

function return_null() {
	return null;
}

function throws_exception($x) {
	throw new Exception("Test exception");
}

function throws_value_error($x) {
	throw new ValueError("Test value error");
}

// vim: tabstop=4 shiftwidth=4 noexpandtab autoindent softtabstop=4
