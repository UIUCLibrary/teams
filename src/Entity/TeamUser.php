<?php
namespace Teams\Entity;

use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\Table;
use Omeka\Entity\AbstractEntity;
use Omeka\Entity\User;

/**
 * The current team of a user is derived: the membership with the greatest
 * current_rank, ties broken by the lowest id (first joined). There is no
 * flag that can be unset, so a user with memberships always has exactly
 * one current team.
 *
 * @Entity
 * @Table
 */
class TeamUser extends AbstractEntity
{
    /**
     * @var Team
     * @Id
     * @ManyToOne(
     *     targetEntity="Teams\Entity\Team",
     *     inversedBy="team_users",
     *     cascade={"persist"}
     * )
     * @JoinColumn(
     *     onDelete="cascade",
     *     nullable=false
     * )
     */
    protected $team;

    /**
     * @var User
     * @Id
     * @ManyToOne(
     *     targetEntity="Omeka\Entity\User",
     *     cascade={"persist"}
     * )
     * @JoinColumn(
     *     onDelete="cascade",
     *     nullable=false
     * )
     */
    protected $user;

    /**
     * @ManyToOne(targetEntity="TeamRole", inversedBy="team_users")
     */
    protected $role;

    /**
     * @var int
     * @Column(name="current_rank", type="integer", nullable=false, options={"default": 0})
     */
    protected $current_rank = 0;

    //TODO make this an auto generated column
    /**
     * @Column(type="integer", unique=true)
     */
    protected $id;

    public function __construct(Team $team, User $user, TeamRole $role)
    {
        $this->team = $team;
        $this->user = $user;
        $this->role = $role;
    }

    public function getTeam()
    {
        return $this->team;
    }

    public function setTeam(Team $team)
    {
        $this->team = $team;
    }

    public function getUser()
    {
        return $this->user;
    }

    public function getRole()
    {
        return $this->role;
    }

    public function setRole($role)
    {
        $this->role = $role;
    }

    public function __toString()
    {
        return json_encode([
            'team' => $this->getTeam()->getId(),
            'user' => $this->getUser()->getId(),
        ]);
    }

    public function getCurrentRank(): int
    {
        return (int) $this->current_rank;
    }

    public function setCurrentRank(int $rank): void
    {
        $this->current_rank = $rank;
    }

    public function getId()
    {
        return $this->id;
    }

}
