<?php

declare(strict_types=1);

namespace ElanRegistry\Cron;

use ElanRegistry\DatabaseInterface;
use ElanRegistry\Exceptions\ExceptionLogSummary;
use ElanRegistry\LogCategories;

/**
 * Thin read-only wrapper around the vendored Brevo SDK's
 * `TransactionalEmailsApi::getEmailEventReport()` (`GET /smtp/statistics/events`).
 *
 * Used by the nightly reconciliation job (#1889) to poll Brevo for delivery
 * events, so any event the webhook missed can be backfilled.
 *
 * This exists as a new class rather than reusing the sendinblue plugin's
 * procedural `sendinblue()` function for two reasons. First, `sendinblue()`
 * is the *send* path — it posts a message and returns a send result; this is
 * a *read* path against a different endpoint, with different parameters and
 * a different return shape, so there is nothing to reuse but the credential
 * lookup. Second, and more importantly, `sendinblue()` constructs its
 * transport as a bare `new GuzzleHttp\Client()` with no timeout options set
 * at all. Guzzle's own defaults leave `timeout` and `connect_timeout` at 0
 * (no limit), so a hung Brevo connection there blocks until PHP's own
 * `max_execution_time` kills the request. That is survivable for an
 * interactive send; it is not survivable for a cron job, where a stalled
 * socket would hold the run open indefinitely. This client therefore sets
 * both timeouts explicitly, matching the in-repo precedent set by
 * `LocationService::makeHttpRequest()`'s `CURLOPT_TIMEOUT` — every outbound
 * HTTP call gets an explicit deadline.
 *
 * All failure modes (no API key, missing SDK, DB error, HTTP error)
 * return `null` rather than throwing: a reconciliation poll that cannot reach
 * Brevo should log and skip this cycle, not abort the whole cron run. `null`
 * means the poll itself failed (no API key, missing SDK, HTTP/API
 * exception); `[]` means the poll succeeded and Brevo genuinely returned zero
 * events for the window — same *intent* as
 * {@see BrevoSuppressionSyncClient::fetchBlockedContacts()}'s null-on-failure
 * signal (so a caller can tell "nothing happened" apart from "nothing to
 * report"), though that method's own success shape differs: it returns a
 * single page object (never `[]`), not an array.
 *
 * Because `null` covers both "Brevo is not set up here" (no plg_sendinblue
 * table, no key) and a pre-flight fault (the settings read failed, or a key
 * is set but the SDK is missing or does not load), {@see readiness()} runs
 * the same pre-flight checks and tells the two apart, so the job can ping
 * success for the first and `/fail` for the second (#2480).
 *
 * Not `final`, matching {@see \ElanRegistry\Car\CarRepository} and
 * {@see \ElanRegistry\Car\CarVerificationManager}: this class is an injected
 * collaborator of {@see BrevoEventReconciliationJob}, and the job's unit tests
 * must substitute it (its only real behavior is an outbound HTTP call against
 * an SDK that isn't even on the unit suite's autoloader). Subclassing outside
 * of test doubles is not intended.
 *
 * Routes through {@see \ElanRegistry\Email\BrevoDevOverride} — in local dev
 * (`US_ENVIRONMENT=development` with `BREVO_API_HOST` set), this polls
 * mock-brevo instead of the real Brevo API, so a nightly reconciliation run
 * triggered locally cannot make a live outbound call. The sendinblue
 * plugin's send path reaches mock-brevo too: in development,
 * {@see \ElanRegistry\Email\BrevoDevOverride::applyToSdk()} sets the host on
 * the SDK's shared default `Configuration`, which `sendinblue()` uses. See
 * [Issue #2184](https://github.com/elan-registry/registry/issues/2184).
 *
 * @package ElanRegistry\Cron
 * @since v2.30.2
 * @see https://github.com/elan-registry/registry/issues/1889
 */
class BrevoEventReconciliationClient
{
    /**
     * Seconds to wait for the whole request, and for the connection alone.
     *
     * Explicit values, not Guzzle's unlimited defaults — see the class
     * docblock. Generous enough for a large event page over a slow link,
     * short enough that a stalled Brevo endpoint cannot hold a cron run open.
     */
    private const TIMEOUT_SECONDS = 30;
    private const CONNECT_TIMEOUT_SECONDS = 10;

    /**
     * Vendored Brevo SDK autoloader, relative to the site root.
     *
     * The SDK ships inside the sendinblue plugin and is not wired into the
     * project's own Composer autoloader (see `composer.json`), so it must be
     * required explicitly — the same path `sendinblue()` uses.
     */
    private const SDK_AUTOLOAD_RELATIVE_PATH = 'usersc/plugins/sendinblue/vendor/autoload.php';

    /**
     * Brevo allows 5 requests in a window of 60 seconds on
     * `GET /smtp/statistics/events` (response headers `x-sib-ratelimit-limit`
     * and `x-sib-ratelimit-reset`). The job sends one request for each event
     * type, 7 in a row, so the last ones got a 429 (#2834). A gap of 12
     * seconds (60 / 5) never puts more than 5 requests in one window. A full
     * run takes about 72 seconds.
     */
    private const MIN_SECONDS_BETWEEN_REQUESTS = 12.0;

    /**
     * After a 429, wait for the window to reset, plus this margin.
     * The cap is a little above the 60-second window, so a wait always
     * reaches the reset. It keeps one rate-limited call from holding the cron
     * run open. The fallback, one full window, applies when Brevo sends no
     * reset header.
     */
    private const RETRY_MARGIN_SECONDS = 1;
    private const MAX_RETRY_WAIT_SECONDS = 65;
    private const FALLBACK_RETRY_WAIT_SECONDS = 60;

    /** Time of the last request to Brevo, from microtime(true). Null before the first. */
    private ?float $lastRequestAt = null;

    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    /**
     * Run the pre-flight checks of {@see fetchEvents()} and say whether a poll can run.
     *
     * Writes the same log lines as those checks: a `CronJobSkipped` row for
     * each NOT_CONFIGURED cause and a `CronJobFailure` row for each FAILED
     * cause. It adds no log line of its own. The settings read runs here
     * once and again in each fetchEvents() call.
     *
     * loadSdk() runs only after a key is found, so each SDK fault here is
     * a FAILED: with a key set, Brevo is meant to run on this site.
     *
     * @return BrevoClientReadiness READY if the key is set and the SDK loaded;
     *         NOT_CONFIGURED if the plg_sendinblue table or the key is absent;
     *         FAILED if the plg_sendinblue read failed, or if the key is set
     *         and the SDK autoloader is absent or did not load the API class
     */
    public function readiness(): BrevoClientReadiness
    {
        $apiKey = $this->apiKey();
        if ($apiKey['key'] === null) {
            return $apiKey['readiness'];
        }

        return $this->loadSdk();
    }

    /**
     * Fetch one page of transactional delivery events of one type for the given window.
     *
     * One type per call: in a mixed page, a high-volume type such as
     * `delivered` can push the rare bounce out of the page.
     *
     * The window is inclusive of both dates at day granularity: Brevo's
     * statistics endpoint takes `YYYY-MM-DD` strings, not timestamps, so any
     * time-of-day component of the arguments is discarded. Narrowing to a
     * sub-day window is not possible here and must be done by filtering the
     * returned events on their own `date` field.
     *
     * @param \DateTimeImmutable $startDate Start of the window (date part only)
     * @param \DateTimeImmutable $endDate   End of the window (date part only)
     * @param int                $limit     Page size (Brevo caps this at 2500)
     * @param int                $offset    Zero-based offset into the result set
     * @param string             $eventType Brevo's name of the event type to fetch
     *                                      (for example `hardBounces`, `delivered`)
     * @return \Brevo\Client\Model\GetEmailEventReportEvents[]|null Null if
     *         there is no API key, the SDK is not loaded, or the API call
     *         fails — never
     *         throws (a reconciliation job's polling failure should be
     *         logged and skipped this cycle, not crash the whole run). An
     *         empty array means the poll succeeded and Brevo returned no
     *         events for the window.
     */
    public function fetchEvents(
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
        int $limit,
        int $offset,
        string $eventType
    ): ?array {
        $apiKey = $this->apiKey()['key'];
        if ($apiKey === null) {
            return null;
        }

        try {
            $apiInstance = $this->createApi($apiKey);
            if ($apiInstance === null) {
                return null;
            }

            // Positional arguments, per the generated SDK signature:
            //   getEmailEventReport($limit, $offset, $startDate, $endDate, $days,
            //       $email, $event, $tags, $messageId, $templateId, $sort)
            // Past $endDate, the job uses only the $event filter. The other
            // optional filters are passed explicitly as null rather than
            // omitted because $sort's default ('desc') sits at the end of the
            // list and cannot be reached otherwise; 'desc' is kept, so paging
            // walks newest-first consistently across calls.
            $report = $this->requestReport($apiInstance, [
                $limit,
                $offset,
                $startDate->format('Y-m-d'),
                $endDate->format('Y-m-d'),
                null,
                null,
                $eventType,
                null,
                null,
                null,
                'desc',
            ]);

            return $report->getEvents() ?? [];
        } catch (\Throwable $e) {
            // Guzzle/the SDK raise on connection failure, timeout, and any
            // non-2xx response (\Brevo\Client\ApiException). Caught as
            // \Throwable rather than a narrower type because the generated SDK
            // also raises \InvalidArgumentException on malformed arguments and
            // \RuntimeException during response deserialization — none of which
            // should be allowed to abort a cron run.
            // No message: a Brevo API error body can echo a recipient
            // address. An address is personal data, and the logs table must
            // not hold it.
            logger(0, LogCategories::LOG_CATEGORY_CRON_JOB_FAILURE, sprintf(
                'Brevo event reconciliation poll FAILED (event type %s, %s to %s, limit %d, offset %d): %s. '
                . 'No events of this type backfilled this cycle.',
                $eventType,
                $startDate->format('Y-m-d'),
                $endDate->format('Y-m-d'),
                $limit,
                $offset,
                ExceptionLogSummary::of($e)
            ));
            return null;
        }
    }

    /**
     * Send one report request. Keep Brevo's rate limit, and retry once on a 429.
     *
     * The retry waits for the window reset that Brevo reports. A second 429,
     * or any other error, goes to the caller.
     *
     * @param object $api The Brevo API client
     * @param list<mixed> $args Positional arguments of getEmailEventReport()
     * @return object The SDK report
     * @throws \Throwable The error of the last attempt
     */
    private function requestReport(object $api, array $args): object
    {
        $this->waitForRequestSlot();
        try {
            return $this->sendRequest($api, $args);
        } catch (\Throwable $e) {
            if ($e->getCode() !== 429) {
                throw $e;
            }
            $this->pause($this->retryWaitSeconds($e));
            $this->waitForRequestSlot();
            return $this->sendRequest($api, $args);
        }
    }

    /**
     * @param object $api The Brevo API client
     * @param list<mixed> $args Positional arguments of getEmailEventReport()
     */
    private function sendRequest(object $api, array $args): object
    {
        $this->lastRequestAt = microtime(true);
        return $api->getEmailEventReport(...$args);
    }

    /** Wait until the minimum gap since the last request has passed. */
    private function waitForRequestSlot(): void
    {
        if ($this->lastRequestAt === null) {
            return;
        }
        $remaining = self::MIN_SECONDS_BETWEEN_REQUESTS - (microtime(true) - $this->lastRequestAt);
        if ($remaining > 0) {
            $this->pause($remaining);
        }
    }

    /**
     * Seconds to wait after a 429.
     *
     * Reads `x-sib-ratelimit-reset` (seconds until the window resets), or
     * `retry-after`, from the SDK exception's response headers.
     */
    private function retryWaitSeconds(\Throwable $e): int
    {
        $headers = method_exists($e, 'getResponseHeaders') ? $e->getResponseHeaders() : [];
        $reset = null;
        if (is_array($headers)) {
            foreach ($headers as $name => $value) {
                $name = strtolower((string) $name);
                if ($name !== 'x-sib-ratelimit-reset' && $name !== 'retry-after') {
                    continue;
                }
                $value = is_array($value) ? reset($value) : $value;
                if (is_numeric($value) && (int) $value >= 0) {
                    $reset = (int) $value;
                    break;
                }
            }
        }

        if ($reset === null) {
            return self::FALLBACK_RETRY_WAIT_SECONDS;
        }

        return min($reset + self::RETRY_MARGIN_SECONDS, self::MAX_RETRY_WAIT_SECONDS);
    }

    /**
     * Sleep. A test seam: a subclass records the wait and does not sleep.
     *
     * @param float $seconds Time to wait
     */
    protected function pause(float $seconds): void
    {
        usleep((int) round($seconds * 1_000_000));
    }

    /**
     * Build the Brevo transactional email API client.
     *
     * A test seam, as in {@see BrevoSuppressionSyncClient::createApi()}: a
     * subclass can return a double that throws, to reach the poll catch of
     * fetchEvents() without a network call. The seam covers the SDK load
     * too, because the SDK may be absent and a seam after loadSdk() could
     * then not be reached. The return type is `?object`, not the SDK class, because
     * a double of another class would fail a native SDK return type when the
     * SDK is absent.
     *
     * @param string $apiKey The Brevo API key
     * @return \Brevo\Client\Api\TransactionalEmailsApi|null The client, or
     *         null if the SDK did not load (loadSdk() has logged why). An
     *         override that returns null must log why too.
     */
    protected function createApi(string $apiKey): ?object
    {
        if ($this->loadSdk() !== BrevoClientReadiness::READY) {
            return null;
        }

        $credentials = \Brevo\Client\Configuration::getDefaultConfiguration()
            ->setApiKey('api-key', $apiKey);
        if ($hostOverride = \ElanRegistry\Email\BrevoDevOverride::hostOverride()) {
            $credentials->setHost($hostOverride);
        }

        return new \Brevo\Client\Api\TransactionalEmailsApi(
            new \GuzzleHttp\Client([
                'timeout' => self::TIMEOUT_SECONDS,
                'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
            ]),
            $credentials
        );
    }

    /**
     * Read the Brevo API key from the sendinblue plugin's settings row.
     *
     * Mirrors the defensive read in
     * {@see \ElanRegistry\Car\VerificationSettings::brevoReady()} rather than
     * the looser style of the plugin's own `sendinblue()` function, which
     * dereferences the row without checking that the query succeeded.
     *
     * @return array{key: string|null, readiness: BrevoClientReadiness} The
     *         key with READY; or a null key with NOT_CONFIGURED (no table, no
     *         key) or FAILED (any other read error)
     */
    private function apiKey(): array
    {
        $this->db->query('SELECT * FROM plg_sendinblue');

        if ($this->db->error()) {
            // SQLSTATE 42S02 = table missing, i.e. the sendinblue plugin was
            // never installed — an expected, non-alarming "no API key".
            // Any other error (connection lost, grants revoked, lock timeout)
            // means the key may well exist and the poll is being skipped for
            // an unrelated infrastructure fault; logged distinctly so an
            // operator investigating a gap in reconciled events is not sent to
            // check a Brevo configuration that is in fact correct.
            $sqlState = (string) ($this->db->errorInfo()[0] ?? '');

            // Category differs by SQLSTATE, not just wording: a missing table
            // means Brevo was never installed here, an expected steady state
            // on any environment without it (dev, a fresh test box), so it is
            // a SKIPPED, not a FAILURE. Any other error genuinely is a fault.
            // Without this split, an environment with no API key would log a
            // "cron job failure" on every claimed run forever, drowning the
            // one category an operator filters on to find real problems.
            logger(
                0,
                $sqlState === '42S02'
                    ? LogCategories::LOG_CATEGORY_CRON_JOB_SKIPPED
                    : LogCategories::LOG_CATEGORY_CRON_JOB_FAILURE,
                sprintf(
                    $sqlState === '42S02'
                        ? 'Brevo event reconciliation: plg_sendinblue table absent (sendinblue plugin not installed) — skipping poll. %s'
                        : 'Brevo event reconciliation FAILED querying plg_sendinblue — skipping poll, but Brevo may in fact be configured. Check DB connectivity/grants on plg_sendinblue. %s',
                    $this->db->errorString() ?: 'unknown'
                )
            );
            return [
                'key' => null,
                'readiness' => $sqlState === '42S02'
                    ? BrevoClientReadiness::NOT_CONFIGURED
                    : BrevoClientReadiness::FAILED,
            ];
        }

        $settings = $this->db->first();
        if (!is_object($settings) || empty($settings->key)) {
            // SKIPPED, not FAILURE: an environment with no Brevo key is
            // a valid setup, and would otherwise log a
            // "failure" every claimed run in perpetuity. NOT_CONFIGURED
            // lets the job ping success for the same reason (#2480).
            logger(0, LogCategories::LOG_CATEGORY_CRON_JOB_SKIPPED, 'Brevo event reconciliation: no Brevo API key configured in plg_sendinblue — skipping poll.');
            return ['key' => null, 'readiness' => BrevoClientReadiness::NOT_CONFIGURED];
        }

        return ['key' => (string) $settings->key, 'readiness' => BrevoClientReadiness::READY];
    }

    /**
     * Load the vendored Brevo SDK's autoloader.
     *
     * Idempotent (`require_once`) and safe to call when the SDK is already
     * loaded — for instance when `sendinblue()` ran earlier in the same
     * request. Guarded by a class_exists() short-circuit and a file_exists()
     * check so that a missing autoloader is a logged failure rather than a
     * fatal, which also keeps this class constructible in unit tests without
     * the plugin present.
     *
     * Call it only after apiKey() found a key (readiness() and createApi()
     * both do). With a key set, a missing autoloader is a fault, for example
     * a deploy that deleted the plugin vendor tree, not a site without Brevo.
     *
     * @return BrevoClientReadiness READY if the SDK is available; FAILED if
     *         its autoloader is absent, throws, or does not load the API class
     */
    private function loadSdk(): BrevoClientReadiness
    {
        if (class_exists('\Brevo\Client\Api\TransactionalEmailsApi')) {
            return BrevoClientReadiness::READY;
        }

        global $abs_us_root, $us_url_root;
        $autoload = ($abs_us_root ?? '') . ($us_url_root ?? '') . self::SDK_AUTOLOAD_RELATIVE_PATH;

        if (!file_exists($autoload)) {
            // FAILURE, not SKIPPED: a key is set, so Brevo is meant to run
            // here. A skip would let the job ping success and keep the
            // Verification tab at "Ready" while no poll can run.
            logger(0, LogCategories::LOG_CATEGORY_CRON_JOB_FAILURE, sprintf(
                'Brevo event reconciliation: a Brevo API key is set, but the SDK autoloader is not found at %s'
                . ' — the sendinblue plugin vendor tree looks missing. Skipping poll.',
                $autoload
            ));
            return BrevoClientReadiness::FAILED;
        }

        try {
            require_once $autoload;
        } catch (\Throwable $e) {
            // A \ParseError or \Error from a corrupt/truncated autoloader is
            // not an \Exception, and would otherwise escape both this method
            // and fetchEvents() — breaking fetchEvents()'s documented
            // never-throws contract and surfacing in AbstractCronJob::run()'s
            // catch-all as a generic job failure, with nothing pointing at the
            // SDK. Caught and identified here instead.
            logger(0, LogCategories::LOG_CATEGORY_CRON_JOB_FAILURE, sprintf(
                'Brevo event reconciliation: SDK autoloader at %s failed to load (%s) —'
                . ' the vendored Brevo SDK looks corrupt. Skipping poll.',
                $autoload,
                ExceptionLogSummary::of($e)
            ));
            return BrevoClientReadiness::FAILED;
        }

        if (!class_exists('\Brevo\Client\Api\TransactionalEmailsApi')) {
            // Never silent: without this, a vendor tree that loads but does
            // not define the API class makes every nightly run a no-op that
            // still reports success.
            logger(0, LogCategories::LOG_CATEGORY_CRON_JOB_FAILURE, sprintf(
                'Brevo event reconciliation: SDK autoloader at %s loaded, but'
                . ' \\Brevo\\Client\\Api\\TransactionalEmailsApi is still undefined —'
                . ' the vendored SDK tree looks incomplete. Skipping poll.',
                $autoload
            ));
            return BrevoClientReadiness::FAILED;
        }

        return BrevoClientReadiness::READY;
    }
}
