<?php

namespace Wexample\SymfonyRemoteEcb\Service;

use DateTimeImmutable;
use RuntimeException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Class\RemoteStatus;
use Wexample\SymfonyMoney\Class\ExchangeRate;
use Wexample\SymfonyMoney\Helper\RateHelper;
use Wexample\SymfonyMoney\Interface\ExchangeRateProviderInterface;
use Wexample\SymfonyRemote\Class\AbstractHttpRemote;
use Wexample\SymfonyRemoteEcb\Exception\EcbException;

/**
 * The euro foreign exchange reference rates of the European Central Bank: about
 * thirty currencies against the euro, published each working day around 16:00 CET.
 * A rate between two other currencies goes through the euro.
 *
 * A day without publication (weekend, holiday, today before 16:00) takes the last
 * one before it, up to a week back. Recent days are read from the 90-day feed,
 * older ones from the full history; each feed is cached for a few hours, month
 * by month: a rate needs a week of days, and the whole history — a quarter of
 * a century — read back from the cache at every request would cost more than
 * the rate is worth.
 */
class EcbExchangeRateProvider extends AbstractHttpRemote implements ExchangeRateProviderInterface, ResetInterface
{
    public const string KEY = 'ecb';

    public const string DEFAULT_URL = 'https://www.ecb.europa.eu/stats/eurofxref';

    public const string FEED_DAILY = 'eurofxref-daily.xml';
    public const string FEED_90_DAYS = 'eurofxref-hist-90d.xml';
    public const string FEED_HISTORY = 'eurofxref-hist.xml';

    private const int LOOK_BACK_DAYS = 7;

    private const int CACHE_TTL = 6 * 3600;

    /** @var array<string, array<string, array<string, array<string, string>>>> Feed → month → day → currency → rate against the euro, as fetched. */
    private array $feeds = [];

    /** @var array<string, array<string, array<string, array<string, string>>>> Feed → month → day → currency → rate against the euro, as read. */
    private array $months = [];

    public function __construct(
        HttpClientInterface $httpClient,
        private readonly string $url = self::DEFAULT_URL,
        private readonly ?CacheInterface $cache = null,
        ClientOptions $options = new ClientOptions(),
    ) {
        parent::__construct($httpClient, $options);
    }

    /**
     * The feed changes every day: a worker living longer must read it again.
     */
    public function reset(): void
    {
        $this->feeds = [];
        $this->months = [];
    }

    public function getKey(): string
    {
        return self::KEY;
    }

    public function getLabel(): string
    {
        return 'European Central Bank exchange rates';
    }

    protected function probe(): RemoteStatus
    {
        return $this->checkHealth($this->feedUrl(self::FEED_DAILY));
    }

    protected function createException(
        string $message,
        ?Throwable $previous = null
    ): RuntimeException {
        return new EcbException($message, $previous);
    }

    public function getRate(
        string $from,
        string $to,
        DateTimeImmutable $date
    ): ?ExchangeRate {
        $from = strtoupper($from);
        $to = strtoupper($to);
        $found = $this->findDay($date);

        if (null === $found) {
            return null;
        }

        [$day, $rates] = $found;
        $rates['EUR'] = '1';

        if (! isset($rates[$from], $rates[$to])) {
            return null;
        }

        // Both against the euro: from → to = rate(to) / rate(from).
        $scaled = RateHelper::mulDiv(
            (new ExchangeRate('EUR', $to, $rates[$to], $day))->scaled(),
            ExchangeRate::SCALE,
            (new ExchangeRate('EUR', $from, $rates[$from], $day))->scaled(),
        );

        return new ExchangeRate($from, $to, ExchangeRate::format($scaled), $day, 'ecb');
    }

    /**
     * @return array{0: DateTimeImmutable, 1: array<string, string>}|null
     */
    private function findDay(DateTimeImmutable $date): ?array
    {
        $feed = $date >= new DateTimeImmutable('-85 days') ? self::FEED_90_DAYS : self::FEED_HISTORY;

        for ($back = 0; $back <= self::LOOK_BACK_DAYS; ++$back) {
            $day = $date->setTime(0, 0)->modify(sprintf('-%d days', $back));
            $days = $this->loadMonth($feed, $day->format('Y-m'));

            if (isset($days[$day->format('Y-m-d')])) {
                return [$day, $days[$day->format('Y-m-d')]];
            }
        }

        return null;
    }

    /**
     * @return array<string, array<string, string>> day → currency → rate, empty for a month the feed does not hold
     */
    private function loadMonth(
        string $feed,
        string $month
    ): array {
        return $this->months[$feed][$month] ??= null === $this->cache
            ? $this->loadFeed($feed)[$month] ?? []
            : $this->loadCachedMonth($feed, $month);
    }

    /**
     * The feed's months stand apart in the cache, beside the list of those it
     * holds: a month missing from the list has no rate, without the feed being
     * fetched again to learn it; one on the list but gone from the cache —
     * evicted on its own — is read from the feed again.
     *
     * @return array<string, array<string, string>>
     */
    private function loadCachedMonth(
        string $feed,
        string $month
    ): array {
        $prefix = 'wexample_remote_ecb_'.str_replace(['-', '.'], '_', $feed).'_';
        $fetched = null;

        $held = $this->cache->get($prefix.'months', function (ItemInterface $item) use ($feed, &$fetched): array {
            $item->expiresAfter(self::CACHE_TTL);
            $fetched = $this->loadFeed($feed);

            return array_keys($fetched);
        });

        // Written once the list is, outside its callback; INF has each month
        // replaced rather than a copy from an earlier fetch kept.
        foreach ($fetched ?? [] as $fetchedMonth => $days) {
            $this->cache->get($prefix.$fetchedMonth, function (ItemInterface $item) use ($days): array {
                $item->expiresAfter(self::CACHE_TTL);

                return $days;
            }, INF);
        }

        if (! in_array($month, $held, true)) {
            return [];
        }

        return $this->cache->get($prefix.$month, function (ItemInterface $item) use ($feed, $month): array {
            $item->expiresAfter(self::CACHE_TTL);

            return $this->loadFeed($feed)[$month] ?? [];
        });
    }

    /**
     * @return array<string, array<string, array<string, string>>> month → day → currency → rate
     */
    private function loadFeed(string $feed): array
    {
        if (! isset($this->feeds[$feed])) {
            $months = [];

            foreach ($this->fetch($feed) as $day => $rates) {
                $months[substr($day, 0, 7)][$day] = $rates;
            }

            $this->feeds[$feed] = $months;
        }

        return $this->feeds[$feed];
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function fetch(string $feed): array
    {
        return $this->request('GET', $this->feedUrl($feed), [], static function (ResponseInterface $response) use ($feed): array {
            if (200 !== $response->getStatusCode()) {
                throw new EcbException(sprintf('The ECB answered HTTP %d for %s.', $response->getStatusCode(), $feed));
            }

            $days = self::parse($response->getContent());

            // Each feed holds a day at least: XML without one — a notice, a vocabulary that moved — is not
            // the feed, and read as rates it would be kept for hours as every currency having none.
            if ([] === $days) {
                throw new EcbException(sprintf('The ECB feed %s holds no day of rates.', $feed));
            }

            return $days;
        });
    }

    /**
     * The ECB's XML, day by day.
     *
     * @return array<string, array<string, string>>
     */
    public static function parse(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        $document = simplexml_load_string($xml);
        libxml_use_internal_errors($previous);

        if (false === $document) {
            throw new EcbException('The ECB feed is no XML.');
        }

        $document->registerXPathNamespace('ecb', 'http://www.ecb.int/vocabulary/2002-08-01/eurofxref');
        $days = [];

        foreach ($document->xpath('//ecb:Cube[@time]') ?: [] as $day) {
            $rates = [];

            foreach ($day->children() as $rate) {
                $rates[(string) $rate['currency']] = (string) $rate['rate'];
            }

            $days[(string) $day['time']] = $rates;
        }

        return $days;
    }

    private function feedUrl(string $feed): string
    {
        return rtrim($this->url, '/').'/'.$feed;
    }
}
