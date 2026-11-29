<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/FeedStats.php';
require_once __DIR__ . '/lib/SiteRules.php';

/**
 * hi-refresh: refreshes feeds without a cron job, each feed at its own pace.
 *
 * Three triggers start a refresh run ("sweep"):
 * - visits: any page or background request of a logged-in user, once the response is sent (PHP-FPM);
 * - ping: a URL with a secret key, called by an online cron service such as cron-job.org;
 * - cron: FreshRSS's own actualize script, when there is one (only the pace below then applies).
 *
 * Pace: a feed that keeps the default refresh rate is checked about as often as it publishes,
 * between FreshRSS's minimum rate and a maximum one. Feeds paused by their site are skipped quietly.
 * Feeds whose articles are read come first; feeds never read wait twice as long.
 *
 * Sites: a rule leaves some seconds between two requests to a site; a feed whose site is not ready
 * waits a little when the run has time, else goes to the next run.
 *
 * Quiet hours: visits and the ping start nothing during them.
 *
 * It is a system extension, so that its hooks also run for the ping URL (api/misc.php) and for a cron.
 */
final class HiRefreshExtension extends Minz_Extension {
	public const DEFAULT_INTERVAL = 5;	// minutes between two runs started by visits
	public const DEFAULT_MAX_FEEDS = 15;
	public const DEFAULT_BUDGET = 25;	// seconds of refreshing per run
	public const DEFAULT_MAX_TTL = 24;	// hours
	/** Publication history used to measure how often a feed publishes. */
	private const WINDOW = 30 * 86400;
	/** A lock older than this was left by a run that died. */
	private const LOCK_STALE = 600;
	private const LOG_SIZE = 30;
	/** Pings closer than this to the previous run are answered without refreshing. */
	private const MIN_PING_GAP = 50;
	/** Longest wait for a site inside a run; a longer one sends the feed to the next run. */
	private const MAX_SITE_WAIT = 10;
	/** A feed is "never read" when none of at least this many recent articles was read. */
	private const UNREAD_MIN = 5;

	/** End (microtime) of the run this extension is doing; 0 when none. */
	private float $deadline = 0.0;
	/** @var array<int,array{0:int,1:int,2:int}>|null Feed id => [articles published in the window, date of the oldest, read] */
	private ?array $counts = null;
	private ?HiRefresh\SiteRules $rules = null;

	#[\Override]
	public function init(): void {
		parent::init();
		$this->registerTranslates();
		$this->registerHook(Minz_HookType::FreshrssInit, [$this, 'onInit']);
		$this->registerHook(Minz_HookType::FeedsListBeforeActualize, [$this, 'orderFeeds']);
		$this->registerHook(Minz_HookType::FeedBeforeActualize, [$this, 'beforeActualize']);
		$this->registerHook(Minz_HookType::FeedsAfterActualize, [$this, 'afterActualize']);
		$this->registerHook(Minz_HookType::ApiMisc, [$this, 'apiPing']);
	}

	// ------------------------------------------------------------------ settings

	public function visitsEnabled(): bool {
		return $this->getUserConfigurationBool('visits') ?? true;
	}

	/** Minutes between two runs started by visits. */
	public function interval(): int {
		return max(1, min(120, $this->getUserConfigurationInt('interval') ?? self::DEFAULT_INTERVAL));
	}

	public function maxFeeds(): int {
		return max(1, min(200, $this->getUserConfigurationInt('max_feeds') ?? self::DEFAULT_MAX_FEEDS));
	}

	/** Seconds of refreshing per run. */
	public function budget(): int {
		return max(5, min(120, $this->getUserConfigurationInt('budget') ?? self::DEFAULT_BUDGET));
	}

	public function adaptive(): bool {
		return $this->getUserConfigurationBool('adaptive') ?? true;
	}

	/** Longest wait between two checks of a feed, in hours. */
	public function maxTtlHours(): int {
		return max(1, min(168, $this->getUserConfigurationInt('max_ttl') ?? self::DEFAULT_MAX_TTL));
	}

	public function token(): string {
		return $this->getUserConfigurationString('token') ?? '';
	}

	/** Read feeds first, never-read feeds less often. */
	public function favorRead(): bool {
		return $this->getUserConfigurationBool('favor_read') ?? true;
	}

	public function siteRulesText(): string {
		return $this->getUserConfigurationString('site_rules') ?? HiRefresh\SiteRules::DEFAULT;
	}

	public function siteRules(): HiRefresh\SiteRules {
		return $this->rules ??= HiRefresh\SiteRules::parse($this->siteRulesText())[0];
	}

	/** First hour of the quiet hours (0–23), -1 when there are none. */
	public function quietFrom(): int {
		return self::hour($this->getUserConfigurationInt('quiet_from'));
	}

	/** Hour at which the quiet hours end (0–23), -1 when there are none. */
	public function quietTo(): int {
		return self::hour($this->getUserConfigurationInt('quiet_to'));
	}

	private static function hour(?int $hour): int {
		return $hour !== null && $hour >= 0 && $hour <= 23 ? $hour : -1;
	}

	/** Whether visits and the ping must start nothing now, in the user's timezone. */
	public function inQuietHours(): bool {
		$from = $this->quietFrom();
		$to = $this->quietTo();
		if ($from < 0 || $to < 0 || $from === $to) {
			return false;
		}
		$hour = (int)(new DateTimeImmutable('now', self::timezone()))->format('G');
		return $from < $to ? ($hour >= $from && $hour < $to) : ($hour >= $from || $hour < $to);
	}

	public function timezoneName(): string {
		return self::timezone()->getName();
	}

	private static function timezone(): DateTimeZone {
		$name = FreshRSS_Context::hasUserConf() ? FreshRSS_Context::userConf()->timezone : '';
		try {
			return new DateTimeZone($name !== '' ? $name : date_default_timezone_get());
		} catch (Throwable) {
			return new DateTimeZone('UTC');
		}
	}

	/** Shortest wait between two checks of a feed, in seconds: FreshRSS's own minimum. */
	public function minTtl(): int {
		$cache = FreshRSS_Context::systemConf()->limits['cache_duration'] ?? 0;
		return max(60, FreshRSS_Context::userConf()->ttl_default, is_numeric($cache) ? (int)$cache : 0);
	}

	public function maxTtl(): int {
		return max($this->minTtl(), $this->maxTtlHours() * 3600);
	}

	/** Whether PHP can finish the response first and refresh afterwards (PHP-FPM). */
	public static function canRunAfterResponse(): bool {
		return function_exists('fastcgi_finish_request');
	}

	/** URL for an online cron service, or '' without a key. */
	public function pingUrl(): string {
		$token = $this->token();
		$user = Minz_User::name() ?? '';
		if ($token === '' || $user === '') {
			return '';
		}
		$base = rtrim(FreshRSS_Context::systemConf()->base_url, '/');
		return $base . '/api/misc.php?ext=' . rawurlencode($this->getName()) .
			'&user=' . rawurlencode($user) . '&key=' . rawurlencode($token);
	}

	// ---------------------------------------------------------------- triggers

	/** Visits: after the response of a logged-in request, start a run when one is due. */
	public function onInit(): void {
		if (PHP_SAPI === 'cli' || !FreshRSS_Context::hasUserConf() || !FreshRSS_Auth::hasAccess()) {
			return;
		}
		if (Minz_Request::controllerName() === 'extension') {
			Minz_View::appendStyle($this->getFileUrl('hi-refresh.css'));
		}
		if (!$this->visitsEnabled() || !self::canRunAfterResponse() || Minz_Request::is('feed', 'actualize') || $this->inQuietHours()) {
			return;
		}
		$state = $this->readState();
		if (time() - self::int($state['last_sweep'] ?? 0) < $this->interval() * 60) {
			return;
		}
		register_shutdown_function(function (): void {
			$this->runAfterResponse();
		});
	}

	private function runAfterResponse(): void {
		if (session_status() === PHP_SESSION_ACTIVE) {
			session_write_close();
		}
		ignore_user_abort(true);
		if (function_exists('fastcgi_finish_request')) {
			fastcgi_finish_request();
		}
		$this->sweep('visit');
	}

	/** Ping: `api/misc.php?ext=hi-refresh&user=…&key=…`, for cron-job.org and the like. */
	public function apiPing(): void {
		header('Content-Type: text/plain; charset=UTF-8');
		header('Cache-Control: no-store');
		$user = is_string($_GET['user'] ?? null) ? $_GET['user'] : '';
		$key = is_string($_GET['key'] ?? null) ? $_GET['key'] : '';
		if (!FreshRSS_user_Controller::checkUsername($user) || !FreshRSS_user_Controller::userExists($user)) {
			self::deny();
			return;
		}
		FreshRSS_Context::initUser($user);
		if (!FreshRSS_Context::hasUserConf() || !FreshRSS_Context::userConf()->enabled) {
			self::deny();
			return;
		}
		$token = $this->token();
		if ($token === '' || $key === '' || !hash_equals($token, $key)) {
			self::deny();
			return;
		}

		// Same context as a refresh from FreshRSS: the user's language and extensions (e.g. auto-tagging).
		Minz_Translate::init(FreshRSS_Context::userConf()->language);
		Minz_ExtensionManager::enableByList(FreshRSS_Context::userConf()->extensions_enabled, 'user');

		$state = $this->updateState(static function (array $s): array {
			$s['last_ping'] = time();
			return $s;
		});
		if (time() - self::int($state['last_sweep'] ?? 0) < self::MIN_PING_GAP) {
			echo "OK: the previous refresh is less than a minute old, nothing to do\n";
			return;
		}
		if ($this->inQuietHours()) {
			printf("OK: quiet hours (%02d:00 to %02d:00), nothing to do\n", $this->quietFrom(), $this->quietTo());
			return;
		}

		FreshRSS_Factory::createDatabaseDAO()->minorDbMaintenance();
		Minz_ExtensionManager::callHookVoid(Minz_HookType::FreshrssUserMaintenance);
		$result = $this->sweep('ping');
		if ($result['busy']) {
			echo "BUSY: a refresh is already running\n";
		} elseif ($result['error'] !== '') {
			http_response_code(500);
			echo 'ERROR: ', $result['error'], "\n";
		} else {
			printf("OK: %d feed(s) refreshed, %d new article(s), %.1f s\n", $result['feeds'], $result['new'], $result['seconds']);
		}
	}

	private static function deny(): void {
		http_response_code(403);
		echo "Forbidden\n";
	}

	/**
	 * One refresh run, within the limits of the settings.
	 * @return array{busy:bool,feeds:int,new:int,seconds:float,error:string}
	 */
	public function sweep(string $trigger): array {
		$result = ['busy' => false, 'feeds' => 0, 'new' => 0, 'seconds' => 0.0, 'error' => ''];
		$user = Minz_User::name() ?? '';
		$lock = $this->path('sweep.lock');
		if ($user === '' || $lock === '') {
			$result['busy'] = true;
			return $result;
		}
		if (is_file($lock) && time() - (@filemtime($lock) ?: 0) > self::LOCK_STALE) {
			@unlink($lock);
		}
		$handle = @fopen($lock, 'x');
		if ($handle === false) {
			$result['busy'] = true;
			return $result;
		}
		fclose($handle);

		// Mark the run at once, so that the next requests do not start another one.
		$this->updateState(static function (array $s): array {
			$s['last_sweep'] = time();
			return $s;
		});
		$start = microtime(true);
		$this->deadline = $start + $this->budget();
		try {
			if (function_exists('set_time_limit')) {
				@set_time_limit($this->budget() + 120);
			}
			[$feeds, , $new] = FreshRSS_feed_Controller::actualizeFeedsAndCommit(null, null, $this->maxFeeds());
			$result['feeds'] = $feeds;
			$result['new'] = $new;
			invalidateHttpCache($user);
		} catch (Throwable $e) {
			$result['error'] = $e->getMessage();
			Minz_Log::warning('hi-refresh: ' . $e->getMessage());
		} finally {
			$this->deadline = 0.0;
			@unlink($lock);
		}
		$result['seconds'] = round(microtime(true) - $start, 1);
		$this->log($trigger, $result['feeds'], $result['new'], $result['seconds'], $result['error']);
		return $result;
	}

	// -------------------------------------------------------------------- pace

	/**
	 * Hook on the list of feeds of a background refresh: the feeds whose articles are read most come first,
	 * so that they get the places of a run limited in feeds. Otherwise FreshRSS's order (oldest refresh first) stays.
	 * @param array<mixed> $feeds
	 * @return array<mixed>
	 */
	public function orderFeeds(array $feeds): array {
		if (!$this->favorRead() || ($this->deadline <= 0 && PHP_SAPI !== 'cli')) {
			return $feeds;
		}
		$counts = $this->counts();
		$read = static fn (mixed $feed): int => $feed instanceof FreshRSS_Feed ? ($counts[$feed->id()][2] ?? 0) : 0;
		$list = array_values($feeds);
		usort($list, static fn (mixed $a, mixed $b): int => $read($b) <=> $read($a));	// usort is stable
		return $list;
	}

	/** Hook before each feed refresh: holds back the feeds that are not due yet, or whose site is not ready. */
	public function beforeActualize(FreshRSS_Feed $feed): ?FreshRSS_Feed {
		if ($this->deadline > 0 && microtime(true) > $this->deadline) {
			return null;	// Time is up for this run: the next one goes on.
		}
		// A refresh asked for one feed (refresh button, new feed) is never held back.
		if ($this->deadline <= 0 && PHP_SAPI !== 'cli' && Minz_Request::is('feed', 'actualize') && Minz_Request::paramInt('id') !== 0) {
			return $feed;
		}
		if ($feed->mute()) {
			return $feed;	// FreshRSS skips it.
		}
		if ($this->adaptive()) {
			$wait = $this->waitFor($feed);
			$last = self::lastAttempt($feed);
			if ($wait !== null && $last > 0 && time() - $last < $wait) {
				return null;
			}
		}
		$ttl = $feed->ttl() === FreshRSS_Feed::TTL_DEFAULT ? FreshRSS_Context::userConf()->ttl_default : $feed->ttl();
		if (time() <= $feed->lastUpdate() + $ttl) {
			return $feed;	// Not due for FreshRSS either: it skips it without any request.
		}
		// Paused by FreshRSS after a "429 Too Many Requests" or "503": skip it quietly instead of failing again.
		if (FreshRSS_http_Util::getRetryAfter($feed->url(), $feed->proxyParam()) > time()) {
			return null;
		}
		return $this->siteReady($feed) ? $feed : null;
	}

	/**
	 * Applies the rule of the feed's site: waits a little when the run has time for it, else tells to leave the feed
	 * for the next run. Records the request when the feed goes ahead.
	 */
	private function siteReady(FreshRSS_Feed $feed): bool {
		$host = parse_url($feed->url(false), PHP_URL_HOST);
		$rule = is_string($host) ? $this->siteRules()->match($host) : null;
		if ($rule === null) {
			return true;
		}
		[$domain, $gap] = $rule;
		$wait = $this->siteLast($domain) + $gap - time();
		if ($wait > 0) {
			// Only background runs wait; a refresh from the web interface answers at once.
			$room = $this->deadline > 0 ? microtime(true) + $wait < $this->deadline : PHP_SAPI === 'cli';
			if ($wait > self::MAX_SITE_WAIT || !$room) {
				return false;
			}
			sleep($wait);
		}
		$this->updateState(static function (array $s) use ($domain): array {
			$sites = is_array($s['sites'] ?? null) ? $s['sites'] : [];
			$sites[$domain] = time();
			$s['sites'] = array_filter($sites, static fn (mixed $at): bool =>
				is_numeric($at) && time() - (int)$at < HiRefresh\SiteRules::MAX_SECONDS);
			return $s;
		});
		return true;
	}

	/** Last request to a site with a rule. */
	private function siteLast(string $domain): int {
		$sites = $this->readState()['sites'] ?? null;
		return is_array($sites) ? self::int($sites[$domain] ?? 0) : 0;
	}

	/** Whether none of the feed's recent articles was read (with "read feeds first" on). */
	public function neverRead(FreshRSS_Feed $feed): bool {
		[$published, , $read] = $this->counts()[$feed->id()] ?? [0, 0, 0];
		return $this->favorRead() && $published >= self::UNREAD_MIN && $read === 0;
	}

	/**
	 * Seconds to wait between two checks of this feed, or null when FreshRSS decides alone
	 * (feed with its own refresh rate, or muted).
	 */
	public function waitFor(FreshRSS_Feed $feed): ?int {
		if ($feed->mute() || $feed->ttl() !== FreshRSS_Feed::TTL_DEFAULT) {
			return null;
		}
		$min = $this->minTtl();
		$max = $this->maxTtl();
		if ($feed->inError() && time() - $feed->lastUpdate() > $max) {
			return $max;	// Failing for a long time: probably gone, checked once per maximum wait.
		}
		[$published, $oldest] = $this->counts()[$feed->id()] ?? [0, 0, 0];
		// Average time between two articles, over the period the stored articles cover until now.
		$average = $published > 0 ? intdiv(max(0, time() - $oldest), $published) : $max;
		if ($this->neverRead($feed)) {
			$average *= 2;
		}
		return max($min, min($max, $average));
	}

	/** Last time FreshRSS tried to refresh the feed, successfully or not. */
	public static function lastAttempt(FreshRSS_Feed $feed): int {
		$error = $feed->lastError();
		return max($feed->lastUpdate(), $error > 1 ? $error : 0);
	}

	/** @return array<int,array{0:int,1:int,2:int}> */
	private function counts(): array {
		if ($this->counts === null) {
			try {
				$this->counts = (new HiRefresh\FeedStats())->publishedPerFeed(time() - self::WINDOW);
			} catch (Throwable $e) {
				Minz_Log::warning('hi-refresh: ' . $e->getMessage());
				$this->counts = [];
			}
		}
		return $this->counts;
	}

	/**
	 * Hook after a refresh: records the runs of a real cron.
	 * @param array<FreshRSS_Feed> $feeds
	 */
	public function afterActualize(array $feeds, int $nbNewArticles): void {
		if (PHP_SAPI !== 'cli' || $this->deadline > 0) {
			return;
		}
		$this->updateState(static function (array $s): array {
			$s['last_sweep'] = time();
			return $s;
		});
		$this->log('cron', count($feeds), $nbNewArticles, 0.0, '');
	}

	// ---------------------------------------------------------- status page data

	/**
	 * Every feed with its pace, for the status page, the next ones first.
	 * @return list<array{name:string,mode:string,wait:int,last:int,next:int,state:string,unread:bool,site:string}>
	 */
	public function feedRows(): array {
		$rows = [];
		$retry = [];
		foreach (FreshRSS_Factory::createFeedDao()->listFeeds() as $feed) {
			$host = parse_url($feed->url(false), PHP_URL_HOST);
			$rule = is_string($host) ? $this->siteRules()->match($host) : null;
			$wait = $this->adaptive() ? $this->waitFor($feed) : null;
			if ($feed->mute()) {
				$mode = 'muted';
				$wait = 0;
			} elseif ($wait !== null) {
				$mode = 'adaptive';
			} else {
				$mode = $feed->ttl() !== FreshRSS_Feed::TTL_DEFAULT ? 'custom' : 'default';
				$wait = $feed->ttl() !== FreshRSS_Feed::TTL_DEFAULT ? abs($feed->ttl()) : FreshRSS_Context::userConf()->ttl_default;
			}
			$last = self::lastAttempt($feed);
			$state = 'ok';
			if (!$feed->mute()) {
				$key = is_string($host) ? $host : $feed->url(false);
				$retry[$key] ??= FreshRSS_http_Util::getRetryAfter($feed->url(), $feed->proxyParam());
				if ($retry[$key] > time()) {
					$state = 'paused';
				} elseif ($feed->inError()) {
					$state = time() - $feed->lastUpdate() > $this->maxTtl() ? 'dead' : 'error';
				}
			}
			$rows[] = [
				'name' => htmlspecialchars_decode($feed->name(), ENT_QUOTES),
				'mode' => $mode,
				'wait' => $wait,
				'last' => $feed->lastUpdate(),
				'next' => $mode === 'muted' ? PHP_INT_MAX : ($last > 0 ? $last + $wait : 0),
				'state' => $state,
				'unread' => $mode === 'adaptive' && $wait > $this->minTtl() && $this->neverRead($feed),
				'site' => $rule !== null ? $rule[0] : '',
			];
		}
		usort($rows, static fn (array $a, array $b): int => $a['next'] <=> $b['next'] ?: strcasecmp($a['name'], $b['name']));
		return $rows;
	}

	/** @return array{last_sweep:int,last_ping:int,log:list<array{at:int,trigger:string,feeds:int,new:int,seconds:float,error:string}>} */
	public function status(): array {
		$state = $this->readState();
		$log = [];
		foreach (is_array($state['log'] ?? null) ? $state['log'] : [] as $row) {
			if (!is_array($row)) {
				continue;
			}
			$log[] = [
				'at' => self::int($row['at'] ?? 0),
				'trigger' => is_string($row['trigger'] ?? null) ? $row['trigger'] : '',
				'feeds' => self::int($row['feeds'] ?? 0),
				'new' => self::int($row['new'] ?? 0),
				'seconds' => is_numeric($row['seconds'] ?? null) ? (float)$row['seconds'] : 0.0,
				'error' => is_string($row['error'] ?? null) ? $row['error'] : '',
			];
		}
		return [
			'last_sweep' => self::int($state['last_sweep'] ?? 0),
			'last_ping' => self::int($state['last_ping'] ?? 0),
			'log' => array_reverse($log),
		];
	}

	// ------------------------------------------------------------------- state

	private function log(string $trigger, int $feeds, int $new, float $seconds, string $error): void {
		$this->updateState(static function (array $s) use ($trigger, $feeds, $new, $seconds, $error): array {
			$log = is_array($s['log'] ?? null) ? array_values($s['log']) : [];
			$log[] = ['at' => time(), 'trigger' => $trigger, 'feeds' => $feeds, 'new' => $new, 'seconds' => $seconds,
				'error' => mb_substr($error, 0, 300)];
			$s['log'] = array_slice($log, -self::LOG_SIZE);
			return $s;
		});
	}

	/** Path of a file of this extension for the current user, '' without a user. */
	private function path(string $file): string {
		$user = Minz_User::name() ?? '';
		if ($user === '' || !FreshRSS_user_Controller::checkUsername($user)) {
			return '';
		}
		// FreshRSS's own folder for the extension's files (named after the entrypoint, e.g. "HiRefresh").
		$dir = $this->getExtensionUserPath();
		if (!is_dir($dir)) {
			@mkdir($dir, 0770, true);
		}
		self::mergeOldDir(USERS_PATH . '/' . $user . '/extensions/' . $this->getName(), $dir);
		return $dir . '/' . $file;
	}

	/**
	 * Versions up to 1.1.0 wrote into a folder named after the extension ("hi-refresh"), which FreshRSS
	 * tries to move on every request. Moves its newer files into the right folder, then removes it.
	 */
	private static function mergeOldDir(string $old, string $new): void {
		static $done = [];
		if (isset($done[$old]) || $old === $new || !is_dir($old)) {
			return;
		}
		$done[$old] = true;
		foreach (scandir($old) ?: [] as $name) {
			$from = $old . '/' . $name;
			if ($name === '.' || $name === '..' || !is_file($from)) {
				continue;
			}
			$to = $new . '/' . $name;
			if (!is_file($to) || (int)@filemtime($from) > (int)@filemtime($to)) {
				@rename($from, $to);
			} else {
				@unlink($from);
			}
		}
		@rmdir($old);
	}

	/** @return array<string,mixed> */
	private function readState(): array {
		$file = $this->path('state.json');
		if ($file === '' || !is_file($file)) {
			return [];
		}
		// Shared lock: updateState() empties then rewrites the file under an exclusive one.
		$handle = @fopen($file, 'r');
		if ($handle === false) {
			return [];
		}
		$content = '';
		if (flock($handle, LOCK_SH)) {
			$content = stream_get_contents($handle) ?: '';
			flock($handle, LOCK_UN);
		}
		fclose($handle);
		$state = json_decode($content, true);
		return is_array($state) ? self::stringKeys($state) : [];
	}

	/**
	 * Read-modify-write of the state file, locked against the other requests.
	 * @param callable(array<string,mixed>):array<string,mixed> $change
	 * @return array<string,mixed> The new state
	 */
	private function updateState(callable $change): array {
		$file = $this->path('state.json');
		$handle = $file === '' ? false : @fopen($file, 'c+');
		if ($handle === false) {
			return $change([]);
		}
		$state = [];
		if (flock($handle, LOCK_EX)) {
			$old = json_decode(stream_get_contents($handle) ?: '', true);
			$state = $change(is_array($old) ? self::stringKeys($old) : []);
			ftruncate($handle, 0);
			rewind($handle);
			fwrite($handle, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
			fflush($handle);
			flock($handle, LOCK_UN);
		}
		fclose($handle);
		return $state;
	}

	/**
	 * @param array<mixed> $array
	 * @return array<string,mixed>
	 */
	private static function stringKeys(array $array): array {
		$result = [];
		foreach ($array as $key => $value) {
			$result[(string)$key] = $value;
		}
		return $result;
	}

	private static function int(mixed $value): int {
		return is_numeric($value) ? (int)$value : 0;
	}

	// ----------------------------------------------------------- configuration

	#[\Override]
	public function handleConfigureAction(): void {
		parent::handleConfigureAction();
		if (!Minz_Request::isPost()) {
			return;
		}
		if (!FreshRSS_Auth::isCsrfOk()) {
			Minz_Error::error(403);
			return;
		}
		switch (Minz_Request::paramString('hi_action')) {
			case 'token':
				$this->setUserConfigurationValue('token', bin2hex(random_bytes(20)));
				Minz_Request::setGoodNotification(_t('ext.hi_refresh.notif.token_new'));
				return;
			case 'token_remove':
				$this->setUserConfigurationValue('token', '');
				Minz_Request::setGoodNotification(_t('ext.hi_refresh.notif.token_removed'));
				return;
			case 'run':
				$result = $this->sweep('manual');
				if ($result['busy']) {
					Minz_Request::setBadNotification(_t('ext.hi_refresh.notif.busy'));
				} elseif ($result['error'] !== '') {
					Minz_Request::setBadNotification(_t('ext.hi_refresh.notif.failed', $result['error']));
				} else {
					Minz_Request::setGoodNotification(_t('ext.hi_refresh.notif.ran', $result['feeds'], $result['new'],
						number_format($result['seconds'], 1)));
				}
				return;
		}
		$this->setUserConfigurationValue('visits', Minz_Request::paramBoolean('visits'));
		$this->setUserConfigurationValue('interval', max(1, min(120, Minz_Request::paramInt('interval') ?: self::DEFAULT_INTERVAL)));
		$this->setUserConfigurationValue('max_feeds', max(1, min(200, Minz_Request::paramInt('max_feeds') ?: self::DEFAULT_MAX_FEEDS)));
		$this->setUserConfigurationValue('budget', max(5, min(120, Minz_Request::paramInt('budget') ?: self::DEFAULT_BUDGET)));
		$this->setUserConfigurationValue('adaptive', Minz_Request::paramBoolean('adaptive'));
		$this->setUserConfigurationValue('max_ttl', max(1, min(168, Minz_Request::paramInt('max_ttl') ?: self::DEFAULT_MAX_TTL)));
		$this->setUserConfigurationValue('favor_read', Minz_Request::paramBoolean('favor_read'));
		$quiet = static function (string $name): int {
			$value = Minz_Request::paramString($name);
			return self::hour(is_numeric($value) ? (int)$value : null);
		};
		$this->setUserConfigurationValue('quiet_from', $quiet('quiet_from'));
		$this->setUserConfigurationValue('quiet_to', $quiet('quiet_to'));
		$rules = mb_substr(str_replace("\r\n", "\n", Minz_Request::paramString('site_rules', plaintext: true)), 0, 5000);
		$this->setUserConfigurationValue('site_rules', $rules);
		$this->rules = null;
		$invalid = HiRefresh\SiteRules::parse($rules)[1];
		if ($invalid !== []) {
			Minz_Request::setBadNotification(_t('ext.hi_refresh.notif.bad_rules', implode(' · ', array_slice($invalid, 0, 5))));
			return;
		}
		Minz_Request::setGoodNotification(_t('ext.hi_refresh.notif.saved'));
	}
}
