<?php
namespace Teams\Api;

use Doctrine\DBAL\Connection;
use Laminas\I18n\Translator\TranslatorInterface;
use Laminas\Log\LoggerInterface;
use Omeka\Api\Adapter\Manager as AdapterManager;
use Omeka\Api\Manager as OmekaManager;
use Omeka\Api\Request;
use Omeka\Permissions\Acl;
use Teams\Service\CoreProjectionSync;

/**
 * Omeka's API manager, with each outermost write and the core-projection
 * update that follows it in one database transaction (ADR-016).
 *
 * A write's changes to team links are recorded by CoreProjectionSync while
 * the write runs; before committing, the affected core state is
 * recomputed. If the write or the recompute fails, both are rolled back, so
 * Teams and core never disagree. Nested API calls made during a write join
 * its transaction. Reads are not wrapped.
 *
 * Replaces the Omeka\ApiManager service while Teams is active (see
 * config/module.config.php); requires nested transactions with savepoints,
 * which Module::onBootstrap() enables.
 */
class Manager extends OmekaManager
{
    private const WRITES = [
        Request::CREATE,
        Request::BATCH_CREATE,
        Request::UPDATE,
        Request::BATCH_UPDATE,
        Request::DELETE,
        Request::BATCH_DELETE,
    ];

    private CoreProjectionSync $projection;

    private Connection $connection;

    private int $depth = 0;

    public function __construct(
        AdapterManager $adapterManager,
        Acl $acl,
        LoggerInterface $logger,
        TranslatorInterface $translator,
        CoreProjectionSync $projection,
        Connection $connection
    ) {
        parent::__construct($adapterManager, $acl, $logger, $translator);
        $this->projection = $projection;
        $this->connection = $connection;
    }

    public function execute(Request $request)
    {
        if ($this->depth > 0 || !in_array($request->getOperation(), self::WRITES, true)) {
            return parent::execute($request);
        }
        $this->depth++;
        // Changes recorded before this write (made outside the API) are
        // already committed and must survive its rollback.
        $pendingBefore = $this->projection->snapshotPending();
        $this->connection->beginTransaction();
        try {
            $response = parent::execute($request);
            $this->projection->flushPending();
            $this->connection->commit();
            return $response;
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            $this->projection->restorePending($pendingBefore);
            throw $e;
        } finally {
            $this->depth--;
        }
    }
}
