<?php

namespace Tests\Support;

/**
 * Compares output with a committed golden file. Files are rewritten only when RECORD_GOLDEN=1 is set
 * on purpose; a missing file fails the test.
 */
trait ComparesGoldenFiles
{
    protected function assertMatchesGolden(string $name, string $actual): void
    {
        $path = base_path('tests/Fixtures/characterization/'.$name);

        if (getenv('RECORD_GOLDEN') === '1') {
            file_put_contents($path, $actual);
        }

        $this->assertFileExists($path);
        $this->assertSame(file_get_contents($path), $actual, "Behaviour differs from golden file {$name}.");
    }

    /**
     * Stable JSON of a match record. Database ids are dropped because they depend on insert order.
     *
     * @param  array<mixed>  $data
     */
    protected function goldenJson(array $data): string
    {
        return json_encode($this->withoutIds($data), JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function withoutIds(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && ($key === 'id' || str_ends_with($key, '_id'))) {
                continue;
            }
            $clean[$key] = is_array($value) ? $this->withoutIds($value) : $value;
        }

        // jsonb and sqlite do not promise key order.
        if (! array_is_list($clean)) {
            ksort($clean);
        }

        return $clean;
    }
}
