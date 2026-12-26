<?php
namespace Teams\Service;

use Doctrine\DBAL\Connection;
use Laminas\Authentication\AuthenticationService;
use Omeka\Api\Exception\BadRequestException;
use Omeka\Api\Manager as ApiManager;
use Omeka\Entity\User;
use Omeka\Mvc\Status;

/**
 * Request-scoped answer to "who is asking, and which teams apply?".
 *
 * Resolves the current identity and the team ids that scope a search, a
 * site view or a membership list. Reads never write (ADR-018): resolving
 * the current team no longer marks a team_user row current.
 *
 * Membership and team-site rows are read through the database connection,
 * not the API: team-user and team-site searches are ACL-restricted to
 * global admins (pinned by VisibilityContextTest), yet editors resolving
 * their own current team and anonymous visitors browsing a site must both
 * be answered. The connection is reached only from the private read
 * helpers below, which are the service's sole data access.
 *
 * Registered non-shared (see config/module.config.php) so the memoised
 * values cannot outlive the request (or a single API dispatch) they were
 * read for.
 */
final class TeamContext
{
    private ?User $currentUser = null;

    private bool $currentUserResolved = false;

    private ?int $currentTeamId = null;

    private bool $currentTeamIdResolved = false;

    /** @var int[]|null */
    private ?array $userTeamIds = null;

    public function __construct(
        private AuthenticationService $authentication,
        private ApiManager $api,
        private Status $status,
        private Connection $connection,
    ) {
    }

    /**
     * Gets the authenticated user.
     *
     * @return User|null The identity, or null when logged out.
     */
    public function currentUser(): ?User
    {
        if (!$this->currentUserResolved) {
            $identity = $this->authentication->getIdentity();
            $this->currentUser = $identity instanceof User ? $identity : null;
            $this->currentUserResolved = true;
        }
        return $this->currentUser;
    }

    /**
     * Gets the current user's current team id without writing.
     *
     * The membership marked current wins; otherwise the first membership
     * (lowest team_user.id, i.e. the team joined first). Never marks a
     * membership current (ADR-018).
     *
     * @return int|null The team id, or null without a membership.
     */
    public function currentTeamId(): ?int
    {
        if (!$this->currentTeamIdResolved) {
            $this->currentTeamIdResolved = true;
            $userId = $this->currentUser()?->getId();
            if ($userId !== null) {
                $this->currentTeamId = $this->singleTeamId(
                    'SELECT team_id FROM team_user WHERE user_id = ? AND is_current = 1 LIMIT 1',
                    [$userId]
                )
                    ?? $this->singleTeamId(
                        'SELECT team_id FROM team_user WHERE user_id = ? ORDER BY id LIMIT 1',
                        [$userId]
                    );
            }
        }
        return $this->currentTeamId;
    }

    /**
     * Gets the ids of every team the current user belongs to.
     *
     * Resolves through the API, as teamIdsForSearch()'s all_user_teams
     * context always has: a user may only list memberships they may search.
     *
     * @return int[] The team ids, empty when logged out.
     */
    public function userTeamIds(): array
    {
        if ($this->userTeamIds === null) {
            $this->userTeamIds = [];
            $userId = $this->currentUser()?->getId();
            if ($userId !== null) {
                $content = $this->api->search('team-user', ['user' => $userId], ['returnScalar' => 'team'])
                    ->getContent();
                $this->userTeamIds = array_values((array) $content);
            }
        }
        return $this->userTeamIds;
    }

    /**
     * Gets the ids of every team that includes a site.
     *
     * @param int $siteId The site id.
     * @return int[] The team ids, empty when the site is in no team.
     */
    public function teamIdsForSite(int $siteId): array
    {
        return $this->teamIdsForSites([$siteId]);
    }

    /**
     * Gets team ids to filter a search by, as Module::getTeamContext() did.
     *
     * An explicit team_id trumps everything; a site request uses the site's
     * teams; a logged-in user gets their current team (or every team with
     * all_user_teams); otherwise the [0] no-restriction sentinel. An empty
     * array means no restriction only in the sense Module::filterByTeam()
     * already treats it.
     *
     * @param array $query The search query.
     * @return int[] The team ids.
     */
    public function teamIdsForSearch(array $query): array
    {
        // If the query explicitly asks for a team, that trumps all.
        if (isset($query['team_id'])) {
            return $this->teamIdsFromQuery($query['team_id']);
        }

        // Logged-in or not, a public site request uses the site's teams.
        if ($this->status->isSiteRequest()) {
            if (isset($query['site_id'])) {
                $siteIds = array_map('intval', (array) $query['site_id']);
                return $this->teamIdsForSites($siteIds) ?: [0];
            }
            return [0];
        }

        $userId = $this->currentUser()?->getId();
        if ($userId === null) {
            return [0];
        }
        if (isset($query['all_user_teams'])) {
            return $this->userTeamIds();
        }
        return [$this->currentTeamId() ?? 0];
    }

    /**
     * Reproduces getTeamContext()'s team_id handling, bugs included.
     *
     * Known bugs kept on purpose until their own WPs (ADR-018): a scalar
     * team_id still raises the foreach warning pinned by
     * VisibilityContextTest::testKnownBugScalarTeamIdSearchTriggersForeachWarning
     * (the loop runs on $query['team_id'] itself, not the wrapped copy),
     * and an empty array yields the [0] sentinel.
     *
     * @param mixed $teamIds The raw team_id query value.
     * @return int[] The team ids.
     * @throws BadRequestException When a team id is not an integer.
     */
    private function teamIdsFromQuery($teamIds): array
    {
        if (!is_array($teamIds)) {
            $result = [$teamIds];
        }
        foreach ($teamIds as $teamId) {
            if (is_int($teamId)) {
                $result[] = $teamId;
            } else {
                throw new BadRequestException('team id has to be an integer');
            }
        }
        return $result ?? [0];
    }

    /**
     * Reads one team id, or null when the query matches no row.
     *
     * @param string $sql A query selecting a single team_id.
     * @param array $args The bound parameters.
     * @return int|null The team id.
     */
    private function singleTeamId(string $sql, array $args): ?int
    {
        $teamId = $this->connection->fetchOne($sql, array_values($args));
        return $teamId === false ? null : (int) $teamId;
    }

    /**
     * Reads the distinct team ids of the given sites.
     *
     * @param int[] $siteIds The site ids.
     * @return int[] The team ids, empty for no or teamless sites.
     */
    private function teamIdsForSites(array $siteIds): array
    {
        if ($siteIds === []) {
            return [];
        }
        return array_map(
            'intval',
            $this->connection->fetchFirstColumn(
                'SELECT DISTINCT team_id FROM team_site WHERE site_id IN (?)',
                [$siteIds],
                [Connection::PARAM_INT_ARRAY]
            )
        );
    }
}
