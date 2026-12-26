<?php

namespace TeamsTest\Db;

use Omeka\Api\Exception\ValidationException;
use TeamsTest\DbTestCase;

/**
 * Team name validation through the API.
 *
 * A create without an o:name key must fail validation rather than reach the
 * database and violate the NOT NULL constraint on team.name (which closed the
 * entity manager). Updates without o:name keep the existing name; an update
 * sending an empty o:name still fails validation.
 */
class TeamNameValidationTest extends DbTestCase
{
    public function testCreateWithoutNameFailsValidationAndLeavesNoTeamRow(): void
    {
        $before = $this->countTeams();

        $thrown = null;
        try {
            $this->api()->create('team', ['o:description' => 'No name']);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(ValidationException::class, $thrown);
        $errors = $thrown->getErrorStore()->getErrors();
        $this->assertArrayHasKey('o:name', $errors);
        $this->assertNotEmpty($errors['o:name']);
        $this->assertSame($before, $this->countTeams());

        // The entity manager stays usable: a following valid create succeeds.
        $this->createTeam();
        $this->assertSame($before + 1, $this->countTeams());
    }

    public function testCreateWithEmptyNameFailsValidation(): void
    {
        $before = $this->countTeams();

        $thrown = null;
        try {
            $this->api()->create('team', ['o:name' => '']);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(ValidationException::class, $thrown);
        $this->assertArrayHasKey('o:name', $thrown->getErrorStore()->getErrors());
        $this->assertSame($before, $this->countTeams());
    }

    public function testCreateWithWhitespaceOnlyNameFailsValidation(): void
    {
        $before = $this->countTeams();

        $thrown = null;
        try {
            $this->api()->create('team', ['o:name' => '   ']);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(ValidationException::class, $thrown);
        $this->assertArrayHasKey('o:name', $thrown->getErrorStore()->getErrors());
        $this->assertSame($before, $this->countTeams());
    }

    public function testUpdateWithoutNameKeepsExistingName(): void
    {
        $team = $this->createTeam('Original name');

        $this->api()->update('team', $team->id(), ['o:description' => 'Changed']);

        $updated = $this->api()->read('team', $team->id())->getContent();
        $this->assertSame('Original name', $updated->name());
        $this->assertSame('Changed', $updated->description());
    }

    public function testUpdateToEmptyNameFailsValidation(): void
    {
        $team = $this->createTeam('Keep me');

        $thrown = null;
        try {
            $this->api()->update('team', $team->id(), ['o:name' => '']);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(ValidationException::class, $thrown);
        $this->assertArrayHasKey('o:name', $thrown->getErrorStore()->getErrors());

        $updated = $this->api()->read('team', $team->id())->getContent();
        $this->assertSame('Keep me', $updated->name());
    }

    private function countTeams(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM team');
    }
}
