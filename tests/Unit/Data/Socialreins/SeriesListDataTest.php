<?php

namespace Tests\Unit\Data\Socialreins;

use App\Data\Socialreins\SeriesListData;
use PHPUnit\Framework\TestCase;

class SeriesListDataTest extends TestCase
{
    public function test_a_list_without_a_position_appends(): void
    {
        $this->assertSame(['list_id' => 'list-1'], (new SeriesListData('list-1'))->toArray());
    }

    public function test_a_position_is_sent_with_the_list(): void
    {
        $this->assertSame(['list_id' => 'list-1', 'position' => 4], (new SeriesListData('list-1', 4))->toArray());
    }
}
