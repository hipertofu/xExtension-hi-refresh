<?php
declare(strict_types=1);

namespace HiRefresh;

/**
 * Publication statistics of the current user's feeds, used to pace their refresh.
 */
final class FeedStats extends \Minz_ModelPdo {
	/**
	 * Articles published since $since, per feed: how many, and the date of the oldest one.
	 * Archiving may keep only the latest articles of a feed, so the period they cover matters as much as their number.
	 * Dates in the future (wrong feed clocks) are left out.
	 * @return array<int,array{0:int,1:int}> Feed id => [number of articles, date of the oldest]
	 */
	public function publishedPerFeed(int $since): array {
		$sql = <<<'SQL'
			SELECT id_feed, COUNT(*) AS published, MIN(`date`) AS oldest FROM `_entry`
			WHERE `date` >= :since AND `date` <= :until
			GROUP BY id_feed
			SQL;
		$rows = $this->fetchAssoc($sql, [':since' => $since, ':until' => time() + 3600]);
		$stats = [];
		foreach ($rows ?? [] as $row) {
			$id = $row['id_feed'] ?? null;
			$published = $row['published'] ?? null;
			$oldest = $row['oldest'] ?? null;
			if (is_numeric($id) && is_numeric($published) && is_numeric($oldest)) {
				$stats[(int)$id] = [(int)$published, (int)$oldest];
			}
		}
		return $stats;
	}
}
