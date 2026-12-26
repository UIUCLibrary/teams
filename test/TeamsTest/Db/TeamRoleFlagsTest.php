<?php
namespace TeamsTest\Db;

use TeamsTest\DbTestCase;

/**
 * The team-role API exposes the renamed flags can_administer_team and
 * can_administer_sites, and still accepts the legacy keys can_add_users
 * and can_add_site_pages on input for one major version.
 */
class TeamRoleFlagsTest extends DbTestCase
{
    /**
     * Creates a team role through the API with exactly the given flag keys.
     *
     * @param array $flagKeys
     * @return \Teams\Api\Representation\TeamRoleRepresentation
     */
    private function createRoleWith(array $flagKeys)
    {
        return $this->api()->create('team-role', [
            'o:name' => $this->uniqueName('role'),
            'comment' => 'Fixture team role',
        ] + $flagKeys)->getContent();
    }

    public function testCreateAcceptsNewFlagKeys(): void
    {
        $created = $this->createRoleWith([
            'can_administer_team' => 1,
            'can_administer_sites' => 1,
        ]);
        $this->clearEntityManager();

        $jsonLd = $this->api()->read('team-role', $created->id())->getContent()->getJsonLd();
        $this->assertNotEmpty($jsonLd['can_administer_team']);
        $this->assertNotEmpty($jsonLd['can_administer_sites']);
        $this->assertArrayNotHasKey('can_add_users', $jsonLd);
        $this->assertArrayNotHasKey('can_add_site_pages', $jsonLd);
    }

    public function testCreateAcceptsLegacyFlagKeys(): void
    {
        $created = $this->createRoleWith([
            'can_add_users' => 1,
            'can_add_site_pages' => 1,
        ]);
        $this->clearEntityManager();

        $jsonLd = $this->api()->read('team-role', $created->id())->getContent()->getJsonLd();
        $this->assertNotEmpty($jsonLd['can_administer_team']);
        $this->assertNotEmpty($jsonLd['can_administer_sites']);
    }

    public function testNewKeyTakesPrecedenceOverLegacyKey(): void
    {
        $created = $this->createRoleWith([
            'can_add_users' => 0,
            'can_administer_team' => 1,
        ]);
        $this->clearEntityManager();

        $jsonLd = $this->api()->read('team-role', $created->id())->getContent()->getJsonLd();
        $this->assertNotEmpty($jsonLd['can_administer_team']);
    }
}
