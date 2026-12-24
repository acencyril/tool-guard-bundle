<?php

declare(strict_types=1);

namespace Acencyril\ToolGuardBundle\Budget;

/**
 * The totals in one JSON file (default var/tool_guard/budgets.json; keep it across deploys: a lost
 * file is a budget given back). Read, checked and written under an exclusive lock, renamed over the
 * old file. A file that cannot be read throws, and the guard refuses.
 */
final class FilesystemBudgetStore implements BudgetStore
{
    public function __construct(private readonly string $file)
    {
    }

    public function spend(array $wants): ?array
    {
        $dir = \dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Cannot create "%s".', $dir));
        }
        $lock = fopen($this->file.'.lock', 'c');
        if (false === $lock || !flock($lock, \LOCK_EX)) {
            throw new \RuntimeException(sprintf('Cannot lock "%s".', $this->file));
        }
        try {
            $all = $this->read();
            foreach ($wants as $key => $w) {
                $spent = $all[$key] ?? 0.0;
                // a hair of tolerance: 0.1 + 0.2 must fit in 0.3
                if ($spent + $w['amount'] > $w['max'] + 1e-9 * max(1.0, abs($w['max']))) {
                    return ['key' => $key, 'spent' => $spent];
                }
                $all[$key] = $spent + $w['amount'];
            }
            $tmp = tempnam($dir, '.budgets');
            if (false === $tmp || false === file_put_contents($tmp, json_encode($all, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)) || !rename($tmp, $this->file)) {
                throw new \RuntimeException(sprintf('Cannot write "%s".', $this->file));
            }

            return null;
        } finally {
            flock($lock, \LOCK_UN);
            fclose($lock);
        }
    }

    public function spent(string $key): float
    {
        return $this->read()[$key] ?? 0.0;
    }

    /** @return array<string, float> */
    private function read(): array
    {
        clearstatcache(true, $this->file);
        if (!is_file($this->file)) {
            return [];
        }
        $d = json_decode((string) @file_get_contents($this->file), true);
        if (!\is_array($d)) {
            throw new \RuntimeException(sprintf('The budgets in "%s" cannot be read.', $this->file));
        }
        foreach ($d as $v) {
            if (!\is_int($v) && !\is_float($v)) {
                throw new \RuntimeException(sprintf('The budgets in "%s" cannot be read.', $this->file));
            }
        }

        return array_map(floatval(...), $d);
    }
}
