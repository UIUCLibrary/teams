<?php
namespace Teams\Form\Element;

use Doctrine\ORM\EntityManager;
use Laminas\Form\Element\Text;

class RoleName extends Text
{
    /**
     * @var EntityManager
     */
    protected $entityManager;

    /**
     * @param EntityManager $entityManager
     */
    public function setEntityManager(EntityManager $entityManager)
    {
        $this->entityManager = $entityManager;
    }
}
