<?php

namespace DreamFactory\Core\Semantic\Tests\Unit;

use DreamFactory\Core\Semantic\InvalidDefinition;
use DreamFactory\Core\Semantic\Placeholders;
use PHPUnit\Framework\TestCase;

/** The shared placeholder rule (docs/semantic-fixpass-contract-20261123.md), every vector. */
class PlaceholdersTest extends TestCase
{
    private static function fill(string $filter, string $name, string $type, mixed $value): string
    {
        return Placeholders::fill($filter, [['name' => $name, 'type' => $type]], [$name => $value]);
    }

    private static function rejected(string $filter, string $name, string $type, mixed $value): string
    {
        try {
            $out = self::fill($filter, $name, $type, $value);
        } catch (InvalidDefinition $e) {
            self::assertStringContainsString("param $name", $e->getMessage(), 'the error names the param');
            return $e->getMessage();
        }
        self::fail("expected $filter with " . json_encode($value) . " to be rejected, got $out");
    }

    public function testValidShapes(): void
    {
        $this->assertSame("(dept_no = 'd001')", self::fill("(dept_no = '{d}')", 'd', 'string', 'd001'), 'already quoted');
        $this->assertSame("(dept_no = 'd001')", self::fill('(dept_no = {d})', 'd', 'string', 'd001'), 'bare string is quoted');
        $this->assertSame("(dept_name like '%ale%')", self::fill("(dept_name like '%{q}%')", 'q', 'string', 'ale'), 'inside a LIKE literal, not next to a quote');
        $this->assertSame('(emp_no = 10001)', self::fill('(emp_no = {n})', 'n', 'integer', 10001));
        $this->assertSame('(emp_no = 10001)', self::fill('(emp_no = {n})', 'n', 'integer', '10001'));
        $this->assertSame("(hire_date > '1999-01-01')", self::fill('(hire_date > {t})', 't', 'date', '1999-01-01'));
        $this->assertSame("(hire_date > '1999-01-01 10:30')", self::fill('(hire_date > {t})', 't', 'date', '1999-01-01 10:30'));
        $this->assertSame('(price > 1.5)', self::fill('(price > {p})', 'p', 'number', '1.50'));
        $this->assertSame('(active = true)', self::fill('(active = {b})', 'b', 'boolean', true));
        $this->assertSame('(active = false)', self::fill('(active = {b})', 'b', 'boolean', 'false'));
        $this->assertSame("(dept_no in ('d001'))", self::fill('(dept_no in ({d}))', 'd', 'string', 'd001'));
        $this->assertSame('(note = "a b")', self::fill('(note = "{s}")', 's', 'string', 'a b'), 'double-quoted literal');
        $this->assertSame("(name = 'x') and (tag = 'y')", Placeholders::fill('(name = {a}) and (tag = {b})',
            [['name' => 'a', 'type' => 'string'], ['name' => 'b']], ['a' => 'x', 'b' => 'y']), 'untyped is a string');
    }

    /** Numbers are written as JavaScript writes them, so the daemon fills the same text. */
    public function testNumbersAreWrittenAsJavaScriptWritesThem(): void
    {
        foreach ([
            [1e20, '100000000000000000000'], ['1e21', '1e+21'], [123456789012345.67, '123456789012345.67'], [0.1, '0.1'], ['7.0', '7'],
            [0.00001, '0.00001'], [1.5e-6, '0.0000015'], [-2.5e-5, '-0.000025'], ['1e-7', '1e-7'], [-0.0, '0'], [1.5e16, '15000000000000000'],
        ] as [$in, $out]) {
            $this->assertSame("(price > $out)", self::fill('(price > {p})', 'p', 'number', $in));
        }
        $this->assertSame('(n = 7)', self::fill('(n = {n})', 'n', 'integer', 7.0));
    }

    public function testRejections(): void
    {
        self::rejected('(hire_date > {t})', 't', 'date', "1999-01-01\n");
        self::rejected('(emp_no = {n})', 'n', 'integer', 7.5);
        foreach (['yes', 'TRUE', 1, '0'] as $v) {
            self::rejected('(active = {b})', 'b', 'boolean', $v);
        }
        self::rejected('(dept_no = {d})', 'd', 'string', ' ');
        self::rejected("(dept_no = '{d}')", 'd', 'string', "x') OR (dept_no != 'zz");
        self::rejected('(dept_no = {d})', 'd', 'string', 'a) OR (dept_no != zz');
        self::rejected("(dept_name like '%{q}%')", 'q', 'string', "O'Brien");
        self::rejected('(dept_no = {d})', 'd', 'string', 'a\\b');
        self::rejected('(dept_no = {d})', 'd', 'string', "a\nb");
        self::rejected('(dept_no in ({d}))', 'd', 'string', 'd001,d002');
        self::rejected('(emp_no = {n})', 'n', 'integer', '1 OR 1=1');
        self::rejected('(emp_no = {n})', 'n', 'integer', '1.5');
        self::rejected('(price = {p})', 'p', 'number', 'NaN');
        self::rejected('(hire_date > {t})', 't', 'date', "1999-01-01') OR (1=1");
        self::rejected('(active = {b})', 'b', 'boolean', 'maybe');
        self::rejected('(dept_no = {d})', 'd', 'string', '');
        self::rejected('(dept_no = {d})', 'd', 'string', null);
        self::rejected('(dept_no = {d})', 'd', 'string', ['d001']);
    }

    public function testADateMustExist(): void
    {
        $this->assertSame("(d > '2024-02-29 23:59:59')", self::fill('(d > {t})', 't', 'date', '2024-02-29 23:59:59'));
        foreach (['2025-13-45', '2025-02-29', '2025-00-10', '2025-04-31', '0000-01-01', '2025-01-01 24:00', '2025-01-01 10:60', '2025-01-01T10:30:61'] as $v) {
            $this->assertSame('param t must be a date (YYYY-MM-DD, optionally with HH:MM[:SS])', self::rejected('(d > {t})', 't', 'date', $v), $v);
        }
    }

    public function testQuotesAreNotDoubled(): void
    {
        $out = self::fill("(a = '{d}') and (b = {d})", 'd', 'string', 'v');
        $this->assertSame("(a = 'v') and (b = 'v')", $out);
    }
}
