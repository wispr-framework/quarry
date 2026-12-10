<?php

declare(strict_types=1);

/** The three lines every check needs. Same shape as the other packages. */
final class Harness
{
    private int $checks = 0;

    /** @var list<string> */
    private array $failures = [];

    public function ok(string $label, bool $passed): void
    {
        $this->checks++;

        if ($passed) {
            echo "  ok    {$label}\n";

            return;
        }

        $this->failures[] = $label;
        echo "  FAIL  {$label}\n";
    }

    /** @param callable(): mixed $fn */
    public function throws(string $label, callable $fn, string $expectedClass, ?string $expectedCode = null): void
    {
        $this->checks++;

        try {
            $fn();
        } catch (\Throwable $e) {
            $matches = $e instanceof $expectedClass
                && ($expectedCode === null || (property_exists($e, 'errorCode') && $e->errorCode === $expectedCode));

            if ($matches) {
                echo "  ok    {$label}\n";

                return;
            }

            $this->failures[] = $label . ' (' . $e::class . ': ' . $e->getMessage() . ')';
            echo "  FAIL  {$label} (" . $e::class . ")\n";

            return;
        }

        $this->failures[] = $label . ' (nothing thrown)';
        echo "  FAIL  {$label} (nothing thrown)\n";
    }

    public function report(): int
    {
        echo "\n{$this->checks} checks, " . count($this->failures) . " failure(s)\n";

        foreach ($this->failures as $failure) {
            echo "  - {$failure}\n";
        }

        return $this->failures === [] ? 0 : 1;
    }
}
