<?php
declare(strict_types=1);

namespace HiRefresh;

/**
 * Per-site rules: the seconds to leave between two requests to a site and its subdomains.
 * One rule per line, `domain seconds`, with `#` comments, e.g. `reddit.com 60`.
 */
final class SiteRules {
	public const DEFAULT = "reddit.com 60  # Reddit allows one request per minute without an account";
	public const MAX_SECONDS = 86400;

	/** @param array<string,int> $rules Domain => seconds */
	private function __construct(private readonly array $rules) {}

	/**
	 * @return array{0:self,1:list<string>} The rules, and the lines that are not a rule
	 */
	public static function parse(string $text): array {
		$rules = [];
		$invalid = [];
		foreach (preg_split('/\R/u', $text) ?: [] as $line) {
			$rule = trim(preg_replace('/#.*$/u', '', $line) ?? '');
			if ($rule === '') {
				continue;
			}
			if (preg_match('/^(?:[a-z][a-z0-9+.-]*:\/\/)?(?:\*\.)?\.?([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)\/?\s+(\d{1,6})$/i', $rule, $m) === 1
				&& !str_contains($m[1], '..') && (int)$m[2] >= 1 && (int)$m[2] <= self::MAX_SECONDS) {
				$rules[strtolower($m[1])] = (int)$m[2];
			} else {
				$invalid[] = trim($line);
			}
		}
		return [new self($rules), $invalid];
	}

	/**
	 * The most specific rule for a host.
	 * @return array{0:string,1:int}|null [domain, seconds]
	 */
	public function match(string $host): ?array {
		$host = strtolower(rtrim($host, '.'));
		if ($host === '') {
			return null;
		}
		$best = null;
		foreach ($this->rules as $domain => $seconds) {
			if (($host === $domain || str_ends_with($host, '.' . $domain)) && ($best === null || strlen($domain) > strlen($best[0]))) {
				$best = [$domain, $seconds];
			}
		}
		return $best;
	}

	public function isEmpty(): bool {
		return $this->rules === [];
	}
}
