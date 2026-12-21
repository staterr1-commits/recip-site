<?php

namespace App\Seo\Intel;

/**
 * One problem reported by an E1 run: all stored issues with the same group,
 * code, severity and subject. A finding without a concrete subject (an E1
 * "summary" that names no page or record) is identified by its check code
 * alone; nothing else is invented.
 */
final class Finding
{
    /** @var list<int> */
    public array $issueIds = [];

    /** @var list<array{description: string, recommendation: string, details: mixed}> */
    public array $entries = [];

    public function __construct(
        public readonly string $group,
        public readonly string $code,
        public readonly string $severity,
        public readonly string $subjectType,
        public readonly string $subjectKey,
    ) {}

    /**
     * Identity of the problem across runs: group, code, severity and subject.
     */
    public static function keyOf(string $group, string $code, string $severity, string $subjectType, string $subjectKey): string
    {
        return hash('sha256', implode("\x1F", [$group, $code, $severity, $subjectType, $subjectKey]));
    }

    /**
     * The same, without severity: the place a check looked at.
     */
    public static function placeOf(string $group, string $code, string $subjectType, string $subjectKey): string
    {
        return implode("\x1F", [$group, $code, $subjectType, $subjectKey]);
    }

    public function key(): string
    {
        return self::keyOf($this->group, $this->code, $this->severity, $this->subjectType, $this->subjectKey);
    }

    public function place(): string
    {
        return self::placeOf($this->group, $this->code, $this->subjectType, $this->subjectKey);
    }

    /**
     * Hash of what E1 found (not of row ids or run ids): the same problem,
     * reported the same way, has the same hash in every run.
     */
    public function evidenceHash(): string
    {
        $entries = array_map(fn (array $e) => [$e['description'], $e['recommendation'], self::canonical($e['details'])], $this->entries);
        usort($entries, fn (array $a, array $b) => strcmp(json_encode($a) ?: '', json_encode($b) ?: ''));

        return hash('sha256', json_encode([$this->group, $this->code, $this->severity, $this->subjectType, $this->subjectKey, $entries],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '');
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
