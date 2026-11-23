<?php

namespace DreamFactory\Core\Semantic;

/**
 * Fills {param} placeholders in a DreamFactory filter, by the rule the MCP
 * daemon (df-mcp-server fillArguments) applies too.
 *
 * DreamFactory's filter parser splits on ") OR (" / ") AND (" even inside
 * quotes and has no escape for quotes, so a value is never trusted to stay
 * inside a literal: it is validated by type and anything that could close a
 * literal or a group is rejected rather than escaped.
 *
 * - The filter is scanned left to right tracking quote state. A placeholder
 *   inside a quoted literal ('{d}', '%{q}%') gets the raw validated value;
 *   outside one, strings and dates are wrapped in single quotes.
 * - integer / number: finite numbers only, written as the number.
 * - boolean: true / false.
 * - date: YYYY-MM-DD with an optional time (HH:MM[:SS]).
 * - string (and untyped): no ( ) ' " \ or control characters.
 * - inside an IN (...) list: no comma either.
 * - a missing, null or empty value is an error.
 * Every error names the param.
 */
final class Placeholders
{
    private const DATE = '/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?$/';

    /**
     * @param array<int, array<string, mixed>> $params declared params (name, type)
     * @param array<string, mixed>             $values param name => value
     * @throws InvalidDefinition listing every bad value
     */
    public static function fill(string $filter, array $params, array $values): string
    {
        $types = [];
        foreach ($params as $p) {
            if (is_array($p) && isset($p['name'])) {
                $types[(string) $p['name']] = (string) ($p['type'] ?? 'string');
            }
        }
        $out = '';
        $errors = [];
        $quote = null;      // the quote character of the literal we are in, if any
        $lists = [];        // open parentheses, true for an IN (...) list
        $len = strlen($filter);
        for ($i = 0; $i < $len;) {
            $ch = $filter[$i];
            if ($ch === '{' && preg_match('/\G\{([A-Za-z_][A-Za-z0-9_]*)\}/', $filter, $m, 0, $i)) {
                $name = $m[1];
                $inList = $lists !== [] && end($lists) === true;
                $out .= self::value($name, $types[$name] ?? 'string', $values[$name] ?? null, $quote !== null, $inList, $errors);
                $i += strlen($m[0]);
                continue;
            }
            if ($ch === '\\' && $i + 1 < $len) {
                $out .= $ch . $filter[$i + 1];
                $i += 2;
                continue;
            }
            if ($quote === null && ($ch === "'" || $ch === '"')) {
                $quote = $ch;
            } elseif ($quote !== null && $ch === $quote) {
                $quote = null;
            } elseif ($quote === null && $ch === '(') {
                $lists[] = (bool) preg_match('/\bin\s*$/i', substr($filter, 0, $i));
            } elseif ($quote === null && $ch === ')') {
                array_pop($lists);
            }
            $out .= $ch;
            $i++;
        }
        if ($errors !== []) {
            throw new InvalidDefinition(array_values(array_unique($errors)));
        }

        return $out;
    }

    private static function value(string $name, string $type, mixed $v, bool $quoted, bool $inList, array &$errors): string
    {
        if ($v === null || (is_string($v) && trim($v) === '')) {
            $errors[] = "param $name needs a value";
            return '';
        }
        switch ($type) {
            case 'integer':
            case 'number':
                $n = self::number($v, $type === 'integer');
                if ($n === null) {
                    $errors[] = "param $name must be " . ($type === 'integer' ? 'an integer' : 'a number');
                    return '';
                }
                return $n;
            case 'boolean':
                $b = is_bool($v) ? $v : (is_scalar($v) ? filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null);
                if ($b === null) {
                    $errors[] = "param $name must be true or false";
                    return '';
                }
                return $b ? 'true' : 'false';
            case 'date':
                if (!is_string($v) || !preg_match(self::DATE, $v)) {
                    $errors[] = "param $name must be a date (YYYY-MM-DD, optionally with HH:MM[:SS])";
                    return '';
                }
                return $quoted ? $v : "'$v'";
            default:
                if (!is_string($v) && !is_int($v) && !is_float($v)) {
                    $errors[] = "param $name must be text";
                    return '';
                }
                $v = (string) $v;
                if (preg_match('/[()\'"\\\\\x00-\x1F]/', $v)) {
                    $errors[] = "param $name must not contain ( ) ' \" \\ or control characters";
                    return '';
                }
                if ($inList && str_contains($v, ',')) {
                    $errors[] = "param $name is inside an IN (...) list and must not contain a comma";
                    return '';
                }
                return $quoted ? $v : "'$v'";
        }
    }

    /** The value as a finite number's text (as JavaScript's String(Number(v)) would write it), or null. */
    private static function number(mixed $v, bool $integer): ?string
    {
        if (is_bool($v) || (!is_int($v) && !is_float($v) && !(is_string($v) && is_numeric(trim($v))))) {
            return null;
        }
        $n = is_string($v) ? trim($v) + 0 : $v;
        if (is_float($n) && !is_finite($n)) {
            return null;
        }
        if ($integer && is_float($n) && floor($n) !== $n) {
            return null;
        }
        if ($integer && is_float($n)) {
            return number_format($n, 0, '.', '');
        }

        return (string) $n;
    }
}
