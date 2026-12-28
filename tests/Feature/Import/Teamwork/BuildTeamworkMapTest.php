<?php

namespace Tests\Feature\Import\Teamwork;

use App\Actions\Import\Teamwork\BuildTeamworkMap;
use App\Actions\Import\Teamwork\TeamworkStaging;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class BuildTeamworkMapTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/teamwork-'.Str::random(12);
        config(['services.teamwork.path' => $this->path]);
        $this->stageSite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->path);

        parent::tearDown();
    }

    public function test_each_project_gets_the_side_and_company_of_the_people_who_took_part(): void
    {
        $targets = collect(app(BuildTeamworkMap::class)->handle()['projects'])->keyBy('name');

        $this->assertSame('client', $targets['Acme Website']['sources'][0]['side']);
        $this->assertSame('Acme', $targets['Acme Website']['company'], 'A project under the agency takes its clients’ company.');
        $this->assertSame('subcontractor', $targets['Acme Build']['sources'][0]['side']);
        $this->assertSame('Old Studio Job', $targets['Old Studio Job']['company'], 'A subcontractor’s company is never the client.');
        $this->assertSame('subcontractor', $targets['Internal']['sources'][0]['side'], 'Admin-only work must not default to clients.');
        $this->assertStringStartsWith('CHECK', $targets['Internal']['sources'][0]['why']);
        $this->assertTrue($targets['Internal']['archived']);
        $this->assertSame('Internal', $targets['Internal']['company']);
    }

    public function test_people_become_accounts_merges_or_placeholders(): void
    {
        $people = collect(app(BuildTeamworkMap::class)->handle()['people'])->keyBy('teamwork_id');

        $this->assertSame(['admin', 'create'], [$people[1]['type'], $people[1]['action']]);
        $this->assertSame(['client', 'create', 'Acme'], [$people[2]['type'], $people[2]['action'], $people[2]['company']]);
        $this->assertSame(['subcontractor', 'create', null], [$people[3]['type'], $people[3]['action'], $people[3]['company']]);
        $this->assertSame(['merge', 1], [$people[4]['action'], $people[4]['merge_into']]);
        $this->assertSame('placeholder', $people[5]['action']);
    }

    public function test_likely_halves_of_one_project_are_suggested_never_merged(): void
    {
        $map = app(BuildTeamworkMap::class)->handle();

        $this->assertSame(['Acme Website (client) + Acme Build (subcontractor)'], $map[BuildTeamworkMap::SUGGESTIONS]['merges']);
        $this->assertCount(4, $map['projects']);
    }

    public function test_running_again_keeps_edits_and_suggests_task_pairs_inside_a_merge(): void
    {
        $map = app(BuildTeamworkMap::class)->handle();
        $targets = collect($map['projects'])->keyBy('name');
        $map['projects'] = [[
            'name' => 'Acme', 'company' => 'Acme', 'archived' => false,
            'sources' => [...$targets['Acme Website']['sources'], ...$targets['Acme Build']['sources']],
        ]];
        $map['skip_projects'] = [['teamwork_id' => 30, 'teamwork_name' => 'Internal'], ['teamwork_id' => 40, 'teamwork_name' => 'Old Studio Job']];
        $map['people'][0]['type'] = 'subcontractor';

        $again = app(BuildTeamworkMap::class)->handle($map);

        $this->assertSame(['Acme'], array_column($again['projects'], 'name'));
        $this->assertSame($map['people'], $again['people']);
        $this->assertSame([['title' => 'Fix the header', 'pair' => [100, 200]]], $again[BuildTeamworkMap::SUGGESTIONS]['task_pairs']);
        $this->assertSame([], $again['task_pairs']);
    }

    public function test_tags_take_the_nearest_palette_color_and_unused_ones_are_left_out(): void
    {
        $tags = collect(app(BuildTeamworkMap::class)->handle()['tags'])->keyBy('name');

        $this->assertSame(['red', true], [$tags['Critical']['color'], $tags['Critical']['import']]);
        $this->assertSame(['zinc', false], [$tags['41']['color'], $tags['41']['import']]);
    }

    /**
     * An agency (1) with a client company (2), a subcontractor company (3) and four projects: one with the client,
     * one with the subcontractor, an archived one only the admin touched, and one owned by the subcontractor company.
     */
    private function stageSite(): void
    {
        $person = fn (int $id, string $name, int $companyId, bool $deleted = false): array => [
            'id' => $id, 'firstName' => $name, 'lastName' => 'Doe', 'email' => "{$id}@example.test",
            'companyId' => $companyId, 'deleted' => $deleted, 'isClientUser' => false,
        ];
        $comment = fn (int $id, int $projectId, int $personId): array => ['id' => $id, 'projectId' => $projectId, 'postedByUserId' => $personId, 'deleted' => false];

        foreach ([
            'companies' => [
                ['id' => 1, 'name' => 'Agency', 'isOwner' => true],
                ['id' => 2, 'name' => 'Acme', 'isOwner' => false],
                ['id' => 3, 'name' => 'Studio', 'isOwner' => false],
            ],
            'people' => [
                $person(1, 'Avery', 1), $person(2, 'Casey', 2), $person(3, 'Sam', 3),
                $person(4, 'Avery', 3, deleted: true), $person(5, 'Old', 3, deleted: true),
            ],
            'projects' => [
                ['id' => 10, 'name' => 'Acme Website', 'companyId' => 1, 'status' => 'active'],
                ['id' => 20, 'name' => 'Acme Build', 'companyId' => 2, 'status' => 'active'],
                ['id' => 30, 'name' => 'Internal', 'companyId' => 1, 'status' => 'inactive'],
                ['id' => 40, 'name' => 'Old Studio Job', 'companyId' => 3, 'status' => 'active'],
            ],
            'members' => [
                ['projectId' => 10, 'personId' => 1], ['projectId' => 10, 'personId' => 2],
                ['projectId' => 20, 'personId' => 3], ['projectId' => 30, 'personId' => 1],
            ],
            'tasklists' => [['id' => 11, 'projectId' => 10], ['id' => 21, 'projectId' => 20]],
            'tasks' => [
                ['id' => 100, 'name' => 'Fix the header', 'tasklistId' => 11, 'tagIds' => [7]],
                ['id' => 200, 'name' => 'Fix the Header!', 'tasklistId' => 21, 'tagIds' => []],
            ],
            'comments' => [
                $comment(1, 10, 1), $comment(2, 10, 2), $comment(3, 20, 3), $comment(4, 30, 1),
                // The admin's old subcontractor account: more comments than the client's, but still the admin's.
                $comment(5, 10, 4), $comment(6, 10, 4), $comment(7, 10, 4),
            ],
            'files' => [],
            'timelogs' => [['id' => 1, 'userId' => 3]],
            'tags' => [['id' => 7, 'name' => 'Critical', 'color' => '#d84640'], ['id' => 8, 'name' => '41', 'color' => null]],
        ] as $resource => $rows) {
            app(TeamworkStaging::class)->put($resource, $rows);
        }
    }
}
