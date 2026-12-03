<?php
namespace TeamsTest\Db;

use Omeka\Form\SiteForm;
use TeamsTest\DbTestCase;

/**
 * The Teams field Teams adds to the site edit form.
 */
class SiteFormTest extends DbTestCase
{
    /**
     * A site need not belong to any team.
     */
    public function testTeamsFieldIsNotRequired(): void
    {
        $form = $this->getServiceLocator()->get('FormElementManager')->get(SiteForm::class);

        $this->assertFalse($form->getInputFilter()->get('team')->isRequired());
    }

    /**
     * Submitting the form with every team unchecked sends a null 'team' value
     * (an empty multi-select submits nothing), which Module::siteUpdate()
     * treats as "no teams". Regression: array_diff() once threw a TypeError
     * on the null value.
     */
    public function testSubmittingNullTeamsRemovesEverySiteTeam(): void
    {
        $team = $this->createTeam();
        $site = $this->createSite([$team->id()]);
        $this->clearEntityManager();
        $this->assertSame(1, $this->countTeamSites($site->id(), $team->id()));

        $this->submitSiteForm($site, null);

        $this->assertSame(0, $this->countTeamSites($site->id(), $team->id()));
    }

    private function countTeamSites(int $siteId, int $teamId): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM team_site WHERE site_id = ? AND team_id = ?',
            [$siteId, $teamId]
        );
    }
}
