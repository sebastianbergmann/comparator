<?php declare(strict_types=1);
/*
 * This file is part of sebastian/comparator.
 *
 * (c) Sebastian Bergmann <sebastian@phpunit.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
namespace SebastianBergmann\Comparator;

use function array_column;
use function array_filter;
use function array_is_list;
use function array_key_exists;
use function assert;
use function count;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function ksort;
use function serialize;
use function sprintf;
use function str_replace;
use function trim;
use function usort;
use ReflectionReference;
use SebastianBergmann\Exporter\Exporter;

/**
 * @no-named-arguments Parameter names are not covered by the backward compatibility promise for sebastian/comparator
 *
 * @internal This class is not covered by the backward compatibility promise for sebastian/comparator
 */
class ArrayComparator extends Comparator
{
    public function accepts(mixed $expected, mixed $actual): bool
    {
        return is_array($expected) && is_array($actual);
    }

    /**
     * Arrays are equal if they contain the same key-value pairs.
     * The order of the keys does not matter.
     * The types of key-value pairs do not matter.
     *
     * @param array<mixed> $processed
     *
     * @throws ComparisonFailure
     */
    public function assertEquals(mixed $expected, mixed $actual, float $delta = 0.0, bool $canonicalize = false, bool $ignoreCase = false, array &$processed = []): void
    {
        assert(is_array($expected));
        assert(is_array($actual));

        $isList = false;

        if ($canonicalize) {
            $isList = array_is_list($expected) && array_is_list($actual);

            if ($isList) {
                $expected = $this->sortList($expected);
                $actual   = $this->sortList($actual);
            } else {
                ksort($expected);
                ksort($actual);
            }
        }

        $remaining        = $actual;
        $actualAsString   = "Array (\n";
        $expectedAsString = "Array (\n";
        $equal            = true;
        $exporter         = new Exporter;

        foreach ($expected as $key => $value) {
            unset($remaining[$key]);

            if (!array_key_exists($key, $actual)) {
                if ($canonicalize && $isList) {
                    $expectedAsString .= sprintf(
                        "    %s\n",
                        $exporter->shortenedExport($value),
                    );
                } else {
                    $expectedAsString .= sprintf(
                        "    %s => %s\n",
                        $exporter->export($key),
                        $exporter->shortenedExport($value),
                    );
                }

                $equal = false;

                continue;
            }

            try {
                $comparator = $this->factory()->getComparatorFor($value, $actual[$key]);

                /** @phpstan-ignore arguments.count */
                $comparator->assertEquals($value, $actual[$key], $delta, $canonicalize, $ignoreCase, $processed);

                if ($canonicalize && $isList) {
                    $expectedAsString .= sprintf(
                        "    %s\n",
                        $exporter->shortenedExport($value),
                    );

                    $actualAsString .= sprintf(
                        "    %s\n",
                        $exporter->shortenedExport($actual[$key]),
                    );
                } else {
                    $expectedAsString .= sprintf(
                        "    %s => %s\n",
                        $exporter->export($key),
                        $exporter->shortenedExport($value),
                    );

                    $actualAsString .= sprintf(
                        "    %s => %s\n",
                        $exporter->export($key),
                        $exporter->shortenedExport($actual[$key]),
                    );
                }
            } catch (ComparisonFailure $e) {
                if ($canonicalize && $isList) {
                    $expectedAsString .= sprintf(
                        "    %s\n",
                        $e->getExpectedAsString() !== '' ? $this->indent($e->getExpectedAsString()) : $exporter->shortenedExport($e->getExpected()),
                    );

                    $actualAsString .= sprintf(
                        "    %s\n",
                        $e->getActualAsString() !== '' ? $this->indent($e->getActualAsString()) : $exporter->shortenedExport($e->getActual()),
                    );
                } else {
                    $expectedAsString .= sprintf(
                        "    %s => %s\n",
                        $exporter->export($key),
                        $e->getExpectedAsString() !== '' ? $this->indent($e->getExpectedAsString()) : $exporter->shortenedExport($e->getExpected()),
                    );

                    $actualAsString .= sprintf(
                        "    %s => %s\n",
                        $exporter->export($key),
                        $e->getActualAsString() !== '' ? $this->indent($e->getActualAsString()) : $exporter->shortenedExport($e->getActual()),
                    );
                }

                $equal = false;
            }
        }

        foreach ($remaining as $key => $value) {
            if ($canonicalize && $isList) {
                $actualAsString .= sprintf(
                    "    %s\n",
                    $exporter->shortenedExport($value),
                );
            } else {
                $actualAsString .= sprintf(
                    "    %s => %s\n",
                    $exporter->export($key),
                    $exporter->shortenedExport($value),
                );
            }

            $equal = false;
        }

        $expectedAsString .= ')';
        $actualAsString .= ')';

        if (!$equal) {
            throw new ComparisonFailure(
                $expected,
                $actual,
                $expectedAsString,
                $actualAsString,
                'Failed asserting that two arrays are equal.',
            );
        }
    }

    private function indent(string $lines): string
    {
        return trim(str_replace("\n", "\n    ", $lines));
    }

    /**
     * @param list<mixed> $list
     *
     * @return list<mixed>
     */
    private function sortList(array $list): array
    {
        // The sort only compares arrays with each other when the list contains at least two.
        if (count(array_filter($list, is_array(...))) < 2) {
            usort($list, $this->compare(...));

            return $list;
        }

        // Sorting numeric keys can turn a map into a list. Only use sorted copies to compute the sort keys.
        $items = [];

        foreach ($list as $value) {
            $items[] = [
                'value'   => $value,
                'sortKey' => is_array($value) ? serialize($this->canonicalizeArray($value)) : null,
            ];
        }

        usort($items, fn (array $a, array $b): int => isset($a['sortKey'], $b['sortKey'])
            ? $a['sortKey'] <=> $b['sortKey']
            : $this->compare($a['value'], $b['value']));

        return array_column($items, 'value');
    }

    /**
     * @param array<mixed>        $array
     * @param array<string, true> $seen
     *
     * @return array<mixed>
     */
    private function canonicalizeArray(array $array, array $seen = []): array
    {
        $result = [];

        foreach ($array as $key => $value) {
            if (is_array($value)) {
                // A reference can point back to an ancestor of this array.
                $id = ReflectionReference::fromArrayElement($array, $key)?->getId();

                if ($id === null) {
                    $value = $this->canonicalizeArray($value, $seen);
                } elseif (!isset($seen[$id])) {
                    $value = $this->canonicalizeArray($value, $seen + [$id => true]);
                }
            }

            $result[$key] = $value;
        }

        if (array_is_list($array)) {
            usort($result, $this->compare(...));
        } else {
            ksort($result);
        }

        return $result;
    }

    private function compare(mixed $a, mixed $b): int
    {
        $typeOrderA = $this->typeOrder($a);
        $typeOrderB = $this->typeOrder($b);

        if ($typeOrderA !== $typeOrderB) {
            return $typeOrderA <=> $typeOrderB;
        }

        if (is_object($a) && is_object($b)) {
            $classComparison = $a::class <=> $b::class;

            if ($classComparison !== 0) {
                return $classComparison;
            }

            try {
                $this->factory()->getComparatorFor($a, $b)->assertEquals($a, $b);

                return 0;
            } catch (ComparisonFailure) {
                return serialize($a) <=> serialize($b);
            }
        }

        if (is_array($a) && is_array($b)) {
            return serialize($a) <=> serialize($b);
        }

        return $a <=> $b;
    }

    private function typeOrder(mixed $value): int
    {
        if ($value === null) {
            return 0;
        }

        if (is_bool($value)) {
            return 1;
        }

        if (is_int($value) || is_float($value)) {
            return 2;
        }

        if (is_string($value)) {
            return 3;
        }

        if (is_array($value)) {
            return 4;
        }

        if (is_object($value)) {
            return 5;
        }

        return 6;
    }
}
