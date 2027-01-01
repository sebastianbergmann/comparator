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

use function array_is_list;
use function array_key_exists;
use function array_replace;
use function array_values;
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
use function uasort;
use function usort;
use ArrayIterator;
use ReflectionReference;
use SebastianBergmann\Exporter\Exporter;
use SebastianBergmann\Exporter\ObjectNotSupportedException;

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
     * @throws ObjectNotSupportedException
     */
    public function assertEquals(mixed $expected, mixed $actual, float $delta = 0.0, bool $canonicalize = false, bool $ignoreCase = false, array &$processed = []): void
    {
        assert(is_array($expected));
        assert(is_array($actual));

        $isList = false;

        if ($canonicalize) {
            $isList = array_is_list($expected) && array_is_list($actual);

            if ($isList) {
                $expected = $this->sort($expected);
                $actual   = $this->sort($actual);
            } else {
                ksort($expected);
                ksort($actual);
            }
        }

        $remaining        = $actual;
        $actualAsString   = "Array (\n";
        $expectedAsString = "Array (\n";
        $equal            = true;
        $exporter         = $this->exporter();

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
                        $this->describe($e->getExpectedAsString(), $e->getExpected(), $exporter),
                    );

                    $actualAsString .= sprintf(
                        "    %s\n",
                        $this->describe($e->getActualAsString(), $e->getActual(), $exporter),
                    );
                } else {
                    $expectedAsString .= sprintf(
                        "    %s => %s\n",
                        $exporter->export($key),
                        $this->describe($e->getExpectedAsString(), $e->getExpected(), $exporter),
                    );

                    $actualAsString .= sprintf(
                        "    %s => %s\n",
                        $exporter->export($key),
                        $this->describe($e->getActualAsString(), $e->getActual(), $exporter),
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
                $this->contextLines(),
            );
        }
    }

    private function describe(string $valueAsString, mixed $value, Exporter $exporter): string
    {
        if ($valueAsString !== '') {
            return $this->indent($valueAsString);
        }

        return $exporter->shortenedExport($value);
    }

    private function indent(string $lines): string
    {
        return trim(str_replace("\n", "\n    ", $lines));
    }

    /**
     * Sorts the elements of a list by their canonical form.
     *
     * The elements themselves are returned unchanged: how a nested array is
     * canonicalized for comparison is decided together with the array it is
     * compared with, so the canonical forms are only used to determine the order.
     *
     * @param list<mixed> $list
     *
     * @return list<mixed>
     */
    private function sort(array $list): array
    {
        $canonical = [];

        foreach ($list as $element) {
            if (is_array($element)) {
                $element = $this->canonicalForm($element);
            }

            $canonical[] = $element;
        }

        uasort($canonical, $this->compare(...));

        return array_values(array_replace($canonical, $list));
    }

    /**
     * @param array<mixed>        $array
     * @param array<string, true> $references
     *
     * @return array<mixed>
     */
    private function canonicalForm(array $array, array $references = []): array
    {
        // A new array is built because assigning to an element of $array
        // that is a reference would change the array that is being compared
        $result = [];

        foreach ($array as $key => $element) {
            if (is_array($element)) {
                // Only a reference can make an array contain itself
                $id = ReflectionReference::fromArrayElement($array, $key)?->getId();

                if ($id === null) {
                    $element = $this->canonicalForm($element, $references);
                } elseif (!isset($references[$id])) {
                    $element = $this->canonicalForm($element, $references + [$id => true]);
                }
            }

            $result[$key] = $element;
        }

        if (array_is_list($result)) {
            usort($result, $this->compare(...));
        } else {
            ksort($result);
        }

        return $result;
    }

    /**
     * The values passed to this method must be in canonical form.
     */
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
            return $this->compareArrays($a, $b);
        }

        return $a <=> $b;
    }

    /**
     * @param array<mixed> $a
     * @param array<mixed> $b
     */
    private function compareArrays(array $a, array $b): int
    {
        if (count($a) !== count($b)) {
            return count($a) <=> count($b);
        }

        $other = new ArrayIterator($b);

        foreach ($a as $key => $value) {
            if ($key !== $other->key()) {
                return $this->compare($key, $other->key());
            }

            $result = $this->compare($value, $other->current());

            if ($result !== 0) {
                return $result;
            }

            $other->next();
        }

        return 0;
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
