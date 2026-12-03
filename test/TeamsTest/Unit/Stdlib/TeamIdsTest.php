<?php
namespace TeamsTest\Unit\Stdlib;

use Omeka\Test\TestCase;
use Teams\Stdlib\TeamIds;

class TeamIdsTest extends TestCase
{
    public function testDiffReturnsAddedAndRemovedIds(): void
    {
        [$added, $removed] = TeamIds::diff([1, 2], [2, 3]);

        $this->assertSame([3], $added);
        $this->assertSame([1], $removed);
    }

    public function testDiffTreatsNullSubmissionAsEmpty(): void
    {
        [$added, $removed] = TeamIds::diff([1, 2], null);

        $this->assertSame([], $added);
        $this->assertSame([1, 2], $removed);
    }

    public function testDiffReturnsReindexedLists(): void
    {
        [$added, $removed] = TeamIds::diff([2, 4, 6], [1, 2, 3, 4, 5]);

        $this->assertSame([1, 3, 5], $added);
        $this->assertSame([6], $removed);
        $this->assertSame([0, 1, 2], array_keys($added));
        $this->assertSame([0], array_keys($removed));
    }

    public function testDiffOfIdenticalSetsIsEmpty(): void
    {
        [$added, $removed] = TeamIds::diff([1, 2, 3], [3, 1, 2]);

        $this->assertSame([], $added);
        $this->assertSame([], $removed);
    }

    public function testFromRequestValueReturnsArrayUnchanged(): void
    {
        $this->assertSame([1, 2], TeamIds::fromRequestValue([1, 2]));
        $this->assertSame([], TeamIds::fromRequestValue([]));
    }

    public function testFromRequestValueWrapsScalar(): void
    {
        $this->assertSame([5], TeamIds::fromRequestValue(5));
        $this->assertSame(['5'], TeamIds::fromRequestValue('5'));
        $this->assertSame([null], TeamIds::fromRequestValue(null));
    }
}
