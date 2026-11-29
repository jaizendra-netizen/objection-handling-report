<?php
declare(strict_types=1);
require __DIR__ . '/../src/ObjectionHandlingReport.php';
use OneGTMLab\ObjectionHandlingReport\ObjectionHandlingReport as R;

$fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }
function parseError(string $csv): string { try { R::parseCsv($csv); } catch (InvalidArgumentException $e) { return $e->getMessage(); } return ''; }
$H = "conversation_id,objection,handled_by,outcome\n";

// The sample file, hand-checked (12 rows):
//  Price (rows c01, c02, c05, c06, c09): 5; agent 3, human 1, none 1; agent share 3/5 = 60.0; continued c01, c05 = 2/5 = 40.0
//  Timing: 3; agent 1, human 1, none 1; agent 1/3 = 33.3; continued 2/3 = 66.7
//  Authority: 2; agent 1, human 1; 50.0; continued 2/2 = 100.0
//  Competitor: 2; none 2; agent 0.0; continued 0.0
//  Overall: agent 3 + 1 + 1 + 0 = 5 of 12 = 41.7; none 1 + 1 + 0 + 2 = 4 of 12 = 33.3; most none: Competitor (2)
$res = R::analyze(R::parseCsv((string) file_get_contents(__DIR__ . '/../sample.csv')));
$names = array_column($res['objections'], 'objection');
check('sample: 12 rows, 4 labels', $res['rows'] === 12 && $res['distinct'] === 4);
check('sample: sorted by count desc then name', $names === ['Price', 'Timing', 'Authority', 'Competitor']);
check('sample: first spelling shown (Price, not price)', $names[0] === 'Price' && $names[1] === 'Timing');
[$p, $t, $a, $c] = $res['objections'];
check('Price: 5, agent 3, human 1, none 1', $p['count'] === 5 && $p['agent'] === 3 && $p['human'] === 1 && $p['none'] === 1);
check('Price: agent share 60.0%, continued 40.0%', R::pct($p['agent_share']) === '60.0%' && R::pct($p['continued_share']) === '40.0%');
check('Timing: agent 33.3%, continued 66.7%', $t['count'] === 3 && R::pct($t['agent_share']) === '33.3%' && R::pct($t['continued_share']) === '66.7%');
check('Authority: agent 50.0%, continued 100.0%', R::pct($a['agent_share']) === '50.0%' && R::pct($a['continued_share']) === '100.0%');
check('Competitor: 0.0% and 0.0%, none 2', $c['none'] === 2 && R::pct($c['agent_share']) === '0.0%' && R::pct($c['continued_share']) === '0.0%');
check('overall agent 41.7%, unhandled 33.3%', R::pct($res['agent_share']) === '41.7%' && R::pct($res['none_share']) === '33.3%');
check('most unhandled is Competitor with 2', $res['most_unhandled'] === ['objection' => 'Competitor', 'none' => 2]);

// --min-count hides small objections but keeps the totals over all rows.
$res3 = R::analyze(R::parseCsv((string) file_get_contents(__DIR__ . '/../sample.csv')), 3);
check('min-count 3 shows Price and Timing, hides 2', array_column($res3['objections'], 'objection') === ['Price', 'Timing'] && $res3['hidden'] === 2);
check('min-count does not change the overall totals', R::pct($res3['agent_share']) === '41.7%' && $res3['rows'] === 12);
check('render mentions the hidden count', str_contains(R::render($res3), "hidden by the minimum count: 2 objection labels\n"));
check('render of the full report has no hidden line', !str_contains(R::render($res), 'hidden'));

// Ties by name, case-insensitive matching, and no "most unhandled" line when nobody is left unhandled.
$tie = R::analyze(R::parseCsv($H . "1,Zeta,agent,ended\n2,alpha,human,ended\n3, ALPHA ,agent,continued\n4,Zeta,none,ended\n"));
check('tie on count sorts by name', array_column($tie['objections'], 'objection') === ['alpha', 'Zeta']);
check('labels are trimmed and case-insensitive', $tie['objections'][0]['count'] === 2);
$clean = R::analyze(R::parseCsv($H . "1,Price,agent,continued\n2,Price,HUMAN,Ended\n"));
check('handled_by and outcome are case-insensitive', $clean['objections'][0]['agent'] === 1 && $clean['objections'][0]['human'] === 1 && $clean['objections'][0]['continued'] === 1);
check('no "most unhandled" when nothing is none', $clean['most_unhandled'] === null && !str_contains(R::render($clean), 'most left unhandled'));
$tieNone = R::analyze(R::parseCsv($H . "1,B,none,ended\n2,A,none,ended\n"));
check('tie on none goes to the earlier name', $tieNone['most_unhandled']['objection'] === 'A');

// Errors name the row.
check('bad handled_by names the row', parseError($H . "c1,Price,agent,ended\nc2,Price,robot,ended\n") === "row 2 (conversation c2): bad handled_by 'robot', use agent, human or none");
check('bad outcome names the row', parseError($H . "c1,Price,agent,won\n") === "row 1 (conversation c1): bad outcome 'won', use continued or ended");
check('empty objection', parseError($H . "c1,,agent,ended\n") === 'row 1 (conversation c1): objection is empty');
check('missing columns listed', parseError("conversation_id,objection\nc1,Price\n") === 'missing column(s): handled_by, outcome');
check('wrong cell count', parseError($H . "c1,Price,agent\n") === 'row 1: expected 4 cells, found 3');
check('wrong cell count on a later row does not name the previous conversation', parseError($H . "c1,Price,agent,ended\nc2,Price,agent\n") === 'row 2: expected 4 cells, found 3');
check('empty file', parseError('') === 'the file is empty');
check('header only', parseError($H) === 'the file has a header but no rows');
check('header order, case and BOM are free', count(R::parseCsv("\xEF\xBB\xBFOutcome,Handled_By,Objection,Conversation_ID\nended,none,Price,c1\n")) === 1);

// --min-count values.
check('min-count 1 and 25 ok', R::parseMinCount('1') === 1 && R::parseMinCount('25') === 25);
foreach (['0', '-1', 'abc', '', '1.5', '2x'] as $bad) {
    $msg = '';
    try { R::parseMinCount($bad); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
    check("bad --min-count '$bad' rejected", $msg === "bad --min-count '$bad', use a whole number of 1 or more");
}

// CLI.
$bin = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/objection-handling-report');
$sample = escapeshellarg(__DIR__ . '/../sample.csv');
exec($bin . ' ' . $sample . ' 2>&1', $out, $code);
check('CLI exits 0 on the sample', $code === 0 && $out[0] === 'rows read: 12, objection labels: 4, minimum count: 1 (set by you)' && str_starts_with($out[1], 'Price: count 5, handled by agent 3, human 1, none 1, share handled by agent 60.0%'));
exec($bin . ' --min-count=3 ' . $sample . ' 2>&1', $outB, $codeB);
check('CLI accepts --min-count=3 before the file', $codeB === 0 && in_array('hidden by the minimum count: 2 objection labels', $outB, true));
exec($bin . ' ' . $sample . ' --min-count 0 2>&1', $out2, $code2);
check('CLI exits 1 on a bad --min-count', $code2 === 1 && $out2 === ["error: bad --min-count '0', use a whole number of 1 or more"]);
$tmp = tempnam(sys_get_temp_dir(), 'ohr');
file_put_contents($tmp, $H . "c1,Price,robot,ended\n");
exec($bin . ' ' . escapeshellarg($tmp) . ' 2>&1', $out3, $code3);
check('CLI exits 1 on a bad handled_by and names the row', $code3 === 1 && $out3 === ["error: row 1 (conversation c1): bad handled_by 'robot', use agent, human or none"]);
unlink($tmp);
exec($bin . ' /no/such/file.csv 2>&1', $out4, $code4);
check('CLI exits 2 on a missing file', $code4 === 2 && $out4 === ['error: cannot read /no/such/file.csv']);
exec($bin . ' 2>&1', $out5, $code5);
check('CLI exits 2 with usage when no file is given', $code5 === 2 && str_starts_with($out5[0], 'usage:'));
exec($bin . ' ' . $sample . ' --bogus 2>&1', $out6, $code6);
check('CLI exits 2 on an unknown option', $code6 === 2 && $out6 === ['error: unknown option --bogus']);
exit($fail ? 1 : 0);
