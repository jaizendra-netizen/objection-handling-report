<?php
declare(strict_types=1);

namespace OneGTMLab\ObjectionHandlingReport;

use InvalidArgumentException;

/**
 * Counts objection labels you assigned and shows who handled each one.
 *
 * Input rows: conversation_id, objection (your label), handled_by (agent, human or none),
 * outcome (continued or ended). The tool classifies nothing: it only counts your labels.
 * Objections are matched trimmed and without regard to case; the first spelling seen is shown.
 * Percentages are rounded to 1 decimal.
 */
final class ObjectionHandlingReport
{
    public const COLUMNS = ['conversation_id', 'objection', 'handled_by', 'outcome'];
    public const HANDLERS = ['agent', 'human', 'none'];
    public const OUTCOMES = ['continued', 'ended'];

    /**
     * @return list<array{row:int,conversation_id:string,objection:string,handled_by:string,outcome:string}>
     */
    public static function parseCsv(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $fh = fopen('php://memory', 'r+');
        fwrite($fh, $text);
        rewind($fh);

        $header = null;
        $rows = [];
        $n = 0;
        while (($cells = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($cells === [null] || self::allBlank($cells)) {
                continue;
            }
            $cells = array_map(static fn($c) => trim((string) $c), $cells);
            if ($header === null) {
                $header = array_map('strtolower', $cells);
                $missing = array_values(array_diff(self::COLUMNS, $header));
                if ($missing) {
                    fclose($fh);
                    throw new InvalidArgumentException('missing column(s): ' . implode(', ', $missing));
                }
                continue;
            }
            $n++;
            $r = [];
            try {
                if (count($cells) !== count($header)) {
                    throw new InvalidArgumentException('expected ' . count($header) . ' cells, found ' . count($cells));
                }
                $r = array_combine($header, $cells);
                if ($r['objection'] === '') {
                    throw new InvalidArgumentException('objection is empty');
                }
                $handled = strtolower($r['handled_by']);
                if (!in_array($handled, self::HANDLERS, true)) {
                    throw new InvalidArgumentException("bad handled_by '" . $r['handled_by'] . "', use agent, human or none");
                }
                $outcome = strtolower($r['outcome']);
                if (!in_array($outcome, self::OUTCOMES, true)) {
                    throw new InvalidArgumentException("bad outcome '" . $r['outcome'] . "', use continued or ended");
                }
            } catch (InvalidArgumentException $e) {
                fclose($fh);
                $who = isset($r['conversation_id']) && $r['conversation_id'] !== '' ? ' (conversation ' . $r['conversation_id'] . ')' : '';
                throw new InvalidArgumentException("row $n$who: " . $e->getMessage());
            }
            $rows[] = ['row' => $n, 'conversation_id' => $r['conversation_id'], 'objection' => $r['objection'], 'handled_by' => $handled, 'outcome' => $outcome];
        }
        fclose($fh);
        if ($header === null) {
            throw new InvalidArgumentException('the file is empty');
        }
        if (!$rows) {
            throw new InvalidArgumentException('the file has a header but no rows');
        }
        return $rows;
    }

    /** Parses a --min-count value: a whole number of 1 or more. */
    public static function parseMinCount(string $v): int
    {
        if (!preg_match('/^\d{1,9}$/', $v) || (int) $v < 1) {
            throw new InvalidArgumentException("bad --min-count '$v', use a whole number of 1 or more");
        }
        return (int) $v;
    }

    /**
     * Totals cover every row; $minCount only decides which objections are listed.
     *
     * @param list<array{row:int,conversation_id:string,objection:string,handled_by:string,outcome:string}> $rows
     * @return array<string,mixed>
     */
    public static function analyze(array $rows, int $minCount = 1): array
    {
        $by = [];
        $agent = 0;
        $none = 0;
        foreach ($rows as $r) {
            $key = strtolower($r['objection']);
            if (!isset($by[$key])) {
                $by[$key] = ['objection' => $r['objection'], 'count' => 0, 'agent' => 0, 'human' => 0, 'none' => 0, 'continued' => 0];
            }
            $by[$key]['count']++;
            $by[$key][$r['handled_by']]++;
            if ($r['outcome'] === 'continued') {
                $by[$key]['continued']++;
            }
            if ($r['handled_by'] === 'agent') {
                $agent++;
            } elseif ($r['handled_by'] === 'none') {
                $none++;
            }
        }
        $list = array_values($by);
        usort($list, static fn($a, $b) => [$b['count'], strtolower($a['objection'])] <=> [$a['count'], strtolower($b['objection'])]);

        $shown = [];
        foreach ($list as $o) {
            if ($o['count'] >= $minCount) {
                $o['agent_share'] = 100.0 * $o['agent'] / $o['count'];
                $o['continued_share'] = 100.0 * $o['continued'] / $o['count'];
                $shown[] = $o;
            }
        }

        $worst = null;
        foreach ($list as $o) {
            if ($o['none'] > 0 && ($worst === null || $o['none'] > $worst['none'] || ($o['none'] === $worst['none'] && strtolower($o['objection']) < strtolower($worst['objection'])))) {
                $worst = $o;
            }
        }
        $total = count($rows);
        return [
            'rows' => $total,
            'min_count' => $minCount,
            'distinct' => count($list),
            'hidden' => count($list) - count($shown),
            'objections' => $shown,
            'agent_share' => 100.0 * $agent / $total,
            'none_share' => 100.0 * $none / $total,
            'most_unhandled' => $worst === null ? null : ['objection' => $worst['objection'], 'none' => $worst['none']],
        ];
    }

    public static function pct(float $v): string
    {
        return sprintf('%.1f%%', $v);
    }

    /** @param array<string,mixed> $res */
    public static function render(array $res): string
    {
        $o = 'rows read: ' . $res['rows'] . ', objection labels: ' . $res['distinct'] . ', minimum count: ' . $res['min_count'] . " (set by you)\n";
        foreach ($res['objections'] as $x) {
            $o .= sprintf(
                "%s: count %d, handled by agent %d, human %d, none %d, share handled by agent %s, share where the conversation continued %s\n",
                $x['objection'], $x['count'], $x['agent'], $x['human'], $x['none'],
                self::pct($x['agent_share']), self::pct($x['continued_share'])
            );
        }
        if ($res['hidden'] > 0) {
            $o .= 'hidden by the minimum count: ' . $res['hidden'] . ' objection label' . ($res['hidden'] === 1 ? '' : 's') . "\n";
        }
        $o .= 'overall (all rows): objections ' . $res['rows'] . ', share handled by agent ' . self::pct($res['agent_share'])
            . ', share left unhandled ' . self::pct($res['none_share']) . "\n";
        if ($res['most_unhandled'] !== null) {
            $o .= 'most left unhandled: ' . $res['most_unhandled']['objection'] . ' (' . $res['most_unhandled']['none'] . ")\n";
        }
        return $o;
    }

    /** @param list<string|null> $cells */
    private static function allBlank(array $cells): bool
    {
        foreach ($cells as $c) {
            if (trim((string) $c) !== '') {
                return false;
            }
        }
        return true;
    }
}
