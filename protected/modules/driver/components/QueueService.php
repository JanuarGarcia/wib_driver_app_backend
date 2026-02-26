<?php
/**
 * Driver Queue Service – WIB Riders Driver Queue (post-delivery "Go to Pending?" flow).
 * Table: mt_driver_queue – single row per driver (UNIQUE driver_id).
 * Columns: id, driver_id (UNIQUE), joined_at, status ('queued' = active in queue).
 */
class QueueService
{
	const STATUS_QUEUED = 'queued';

	/** @var CDbConnection */
	protected $db;

	public function __construct()
	{
		$this->db = Yii::app()->db;
	}

	/**
	 * Get table name with schema prefix (e.g. mt_driver_queue).
	 * Yii 1: use tablePrefix, not schema->getTableName (doesn't exist).
	 */
	protected function tableName()
	{
		return $this->db->tablePrefix . 'driver_queue';
	}

	/**
	 * Ensure mt_driver_queue exists with UNIQUE(driver_id). Creates table if missing (idempotent).
	 */
	public function ensureTableExists()
	{
		$table = $this->tableName();
		$sql = "CREATE TABLE IF NOT EXISTS `{$table}` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`driver_id` int(11) NOT NULL,
			`joined_at` datetime NOT NULL,
			`status` varchar(32) NOT NULL DEFAULT 'queued',
			PRIMARY KEY (`id`),
			UNIQUE KEY `driver_id` (`driver_id`),
			KEY `status_joined` (`status`,`joined_at`,`driver_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8";
		$this->db->createCommand($sql)->execute();
		return true;
	}

	/**
	 * Join queue: INSERT or ON DUPLICATE KEY UPDATE joined_at, status = 'queued'.
	 * Returns in_queue: true, position (1-based), joined_at (ISO).
	 */
	public function joinQueue($driver_id)
	{
		$driver_id = (int) $driver_id;
		if ($driver_id <= 0) {
			return array('in_queue' => false, 'position' => null, 'joined_at' => null);
		}
		$this->ensureTableExists();
		$table = $this->tableName();
		$now = date('Y-m-d H:i:s');
		// Single row per driver: insert or update (re-join updates joined_at).
		$sql = "INSERT INTO {$table} (driver_id, status, joined_at) VALUES (:driver_id, :status, :joined_at)
			ON DUPLICATE KEY UPDATE joined_at = :joined_at2, status = :status2";
		$cmd = $this->db->createCommand($sql);
		$cmd->bindValue(':driver_id', $driver_id, PDO::PARAM_INT);
		$cmd->bindValue(':status', self::STATUS_QUEUED, PDO::PARAM_STR);
		$cmd->bindValue(':joined_at', $now, PDO::PARAM_STR);
		$cmd->bindValue(':joined_at2', $now, PDO::PARAM_STR);
		$cmd->bindValue(':status2', self::STATUS_QUEUED, PDO::PARAM_STR);
		$cmd->execute();
		// Build response directly so we always return in_queue: true after successful insert/update.
		$position = $this->calculatePosition($now, $driver_id);
		$joined_at = $this->formatJoinedAt($now);
		return array(
			'in_queue' => true,
			'position' => (int) $position,
			'joined_at' => $joined_at,
		);
	}

	/**
	 * Get queue position (GetDriverQueuePosition). Look up by same driver_id as Join.
	 * If driver has a row in mt_driver_queue, return in_queue: true, position (1-based), joined_at (ISO).
	 */
	public function getQueuePosition($driver_id)
	{
		$driver_id = (int) $driver_id;
		if ($driver_id <= 0) {
			return array('in_queue' => false, 'position' => null, 'joined_at' => null);
		}
		$this->ensureTableExists();
		$table = $this->tableName();
		// Same table as Join; match by driver_id. Accept 'queued' or 'pending' for compatibility.
		$sql = "SELECT id, joined_at, status FROM {$table} WHERE driver_id = :driver_id LIMIT 1";
		$cmd = $this->db->createCommand($sql);
		$cmd->bindValue(':driver_id', $driver_id, PDO::PARAM_INT);
		$entry = $cmd->queryRow();
		if (!$entry || empty($entry['joined_at'])) {
			return array('in_queue' => false, 'position' => null, 'joined_at' => null);
		}
		$position = $this->calculatePosition($entry['joined_at'], $driver_id);
		$joined_at = $this->formatJoinedAt($entry['joined_at']);
		// Ensure position is integer >= 1 and joined_at is string when in queue.
		return array(
			'in_queue' => true,
			'position' => max(1, (int) $position),
			'joined_at' => $joined_at !== null ? $joined_at : date('Y-m-d\TH:i:s', strtotime($entry['joined_at'])),
		);
	}

	/**
	 * Leave queue: delete row (or set status inactive). Driver no longer has a position.
	 * @param int $driver_id
	 * @return array ['success'=>bool, 'message'=>string]
	 */
	public function leaveQueue($driver_id)
	{
		$driver_id = (int) $driver_id;
		$this->ensureTableExists();
		$table = $this->tableName();
		$sql = "DELETE FROM {$table} WHERE driver_id = :driver_id";
		$cmd = $this->db->createCommand($sql);
		$cmd->bindValue(':driver_id', $driver_id, PDO::PARAM_INT);
		$cmd->execute();
		return array('success' => true, 'message' => 'Left queue');
	}

	/**
	 * Assign next driver: select oldest by joined_at ASC, driver_id ASC; remove from queue (delete row).
	 * Transaction-safe with row lock.
	 * @return array ['success'=>bool, 'driver_id'=>int|null, 'queue_id'=>int|null, 'message'=>string]
	 */
	public function assignNextDriver()
	{
		$this->ensureTableExists();
		$table = $this->tableName();
		$tx = $this->db->beginTransaction();
		try {
			$sql = "SELECT id, driver_id FROM {$table}
				WHERE status = :status
				ORDER BY joined_at ASC, driver_id ASC
				LIMIT 1
				FOR UPDATE";
			$cmd = $this->db->createCommand($sql);
			$cmd->bindValue(':status', self::STATUS_QUEUED, PDO::PARAM_STR);
			$row = $cmd->queryRow();
			if (!$row) {
				$tx->commit();
				return array(
					'success' => false,
					'driver_id' => null,
					'queue_id' => null,
					'message' => 'No driver in queue',
				);
			}
			$queue_id = (int) $row['id'];
			$driver_id = (int) $row['driver_id'];
			// Remove from queue so they no longer have a position
			$this->db->createCommand()->delete($table, 'id = :id', array(':id' => $queue_id));
			$tx->commit();
			return array(
				'success' => true,
				'driver_id' => $driver_id,
				'queue_id' => $queue_id,
				'message' => 'Driver assigned',
			);
		} catch (Exception $e) {
			$tx->rollback();
			return array(
				'success' => false,
				'driver_id' => null,
				'queue_id' => null,
				'message' => 'Assignment failed: ' . $e->getMessage(),
			);
		}
	}

	/**
	 * 1-based position: COUNT of active queue rows (queued or pending) with (joined_at, driver_id) <= (this driver).
	 */
	protected function calculatePosition($joined_at, $driver_id)
	{
		$table = $this->tableName();
		$sql = "SELECT COUNT(*) AS cnt FROM {$table}
			WHERE status IN ('queued', 'pending') AND (joined_at < :joined_at OR (joined_at = :joined_at2 AND driver_id <= :driver_id))";
		$cmd = $this->db->createCommand($sql);
		$cmd->bindValue(':joined_at', $joined_at, PDO::PARAM_STR);
		$cmd->bindValue(':joined_at2', $joined_at, PDO::PARAM_STR);
		$cmd->bindValue(':driver_id', $driver_id, PDO::PARAM_INT);
		$row = $cmd->queryRow();
		return max(1, (int) $row['cnt']);
	}

	protected function formatJoinedAt($datetime)
	{
		if (empty($datetime)) {
			return null;
		}
		$ts = strtotime($datetime);
		return date('Y-m-d\TH:i:s', $ts);
	}
}
