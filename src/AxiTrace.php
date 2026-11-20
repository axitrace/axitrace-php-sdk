<?php

declare(strict_types=1);

namespace AxiTrace;

use AxiTrace\Api\EventsApi;
use AxiTrace\Api\Response;
use AxiTrace\Client\HttpClient;
use AxiTrace\Exception\ApiException;
use AxiTrace\Exception\AuthenticationException;
use AxiTrace\Exception\ConfigurationException;
use AxiTrace\Exception\ValidationException;
use AxiTrace\Helper\CookieHelper;
use AxiTrace\Model\ClientIdentity;
use AxiTrace\Model\Event\AddPaymentInfoEvent;
use AxiTrace\Model\Event\AddShippingInfoEvent;
use AxiTrace\Model\Event\AddToCartEvent;
use AxiTrace\Model\Event\BeginCheckoutEvent;
use AxiTrace\Model\Event\EventInterface;
use AxiTrace\Model\Event\FormSubmitEvent;
use AxiTrace\Model\Event\PageViewEvent;
use AxiTrace\Model\Event\ProductViewEvent;
use AxiTrace\Model\Event\RefundEvent;
use AxiTrace\Model\Event\RemoveFromCartEvent;
use AxiTrace\Model\Event\SearchEvent;
use AxiTrace\Model\Event\SelectItemEvent;
use AxiTrace\Model\Event\StartTrialEvent;
use AxiTrace\Model\Event\SubscribeEvent;
use AxiTrace\Model\Event\TransactionEvent;
use AxiTrace\Model\Event\ViewItemListEvent;
use AxiTrace\Model\Money;
use AxiTrace\Model\Product;
use GuzzleHttp\Client as GuzzleClient;

/**
 * Main AxiTrace SDK client.
 *
 * @example
 * // Initialize
 * $axitrace = AxiTrace::init('sk_live_your_secret_key');
 *
 * // Track page view
 * $axitrace->pageView('https://example.com/page');
 *
 * // Track transaction
 * $axitrace->transaction('ORDER-123', 99.99, 89.99, 'USD', 'CARD');
 */
class AxiTrace
{
    /**
     * URL parameters to extract for attribution tracking.
     * These capture ad click IDs and campaign parameters for:
     * - Facebook Conversions API (fbclid, campaign_id, adset_id, ad_id)
     * - Google Ads (gclid, gbraid, wbraid)
     * - TikTok Events API (ttclid)
     * - Other ad platforms (msclkid, twclid, epik, li_fat_id, sccid, rdt_cid, oppref)
     * - UTM parameters for analytics
     */
    private const ATTRIBUTION_URL_PARAMS = [
        // Facebook
        'fbclid',       // Facebook Click ID from ad clicks
        'campaign_id',  // Facebook Dynamic URL Parameter: {{campaign.id}}
        'adset_id',     // Facebook Dynamic URL Parameter: {{adset.id}}
        'ad_id',        // Facebook Dynamic URL Parameter: {{ad.id}}
        // Google
        'gclid',        // Google Click ID
        'gbraid',       // Google App Campaign Click ID (iOS)
        'wbraid',       // Google Web-to-App Click ID
        // TikTok
        'ttclid',       // TikTok Click ID
        // Microsoft/Bing
        'msclkid',      // Microsoft/Bing Click ID
        // Twitter/X
        'twclid',       // Twitter/X Click ID
        // Pinterest
        'epik',         // Pinterest Click ID
        // LinkedIn
        'li_fat_id',    // LinkedIn First-party Ad Tracking ID
        // Snapchat
        'sccid',        // Snapchat Click ID
        // Reddit
        'rdt_cid',      // Reddit Click ID
        // OpenAI Ads
        'oppref',       // OpenAI Ads Click ID
        // UTM Parameters
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_term',
        'utm_content',
        'utm_id',
    ];

    /**
     * Cookie names to extract for attribution tracking.
     * These capture browser/click IDs set by ad platform pixels:
     * - _fbp: Facebook Browser ID (set by FB Pixel)
     * - _fbc: Facebook Click ID Cookie (derived from fbclid)
     * - _ttp: TikTok Browser ID (set by TikTok Pixel)
     * - _ga: Google Analytics Client ID
     */
    private const ATTRIBUTION_COOKIES = [
        '_fbp',      // Facebook Browser ID
        '_fbc',      // Facebook Click ID Cookie
        '_ttp',      // TikTok Browser ID
        '_ga',       // Google Analytics Client ID
        '_rdt_uuid', // Reddit Browser ID (set by the Reddit Pixel)
        '__obref',   // OpenAI Ads Browser Reference (set by the OpenAI Ads pixel)
    ];

    /**
     * Click-id cookies written by the AxiTrace JavaScript SDK, keyed by the param name
     * the ingestion API expects, with the cookie name and the age in days after which
     * the JavaScript SDK itself stops replaying the click.
     *
     * The JavaScript SDK reads a click id from the landing URL and keeps it in a
     * first-party cookie, because the conversion usually happens on a later request
     * whose URL no longer carries it (a form POST, a checkout step, a return visit).
     * Reading only $_GET therefore lost the click on exactly the requests where
     * server-side conversions are sent. A click id in the current URL always wins:
     * a fresh ad click replaces the stored one.
     *
     * Values have the format "v2|<firstSeenMs>|<clickId>". Anything else (including
     * the unprefixed legacy format, which the JavaScript SDK deletes on read) is
     * ignored, and so is a value older than its maximum age.
     */
    private const PERSISTED_CLICK_ID_COOKIES = [
        'gclid' => ['_gclid', 90],
        'gbraid' => ['_gbraid', 90],
        'wbraid' => ['_wbraid', 90],
        'ttclid' => ['_ttclid', 90],
        'rdt_cid' => ['_rdt_cid', 28],
        'oppref' => ['_oppref', 28],
        // Added in JavaScript SDK 0.24.0. The "_axi_" prefix keeps them apart from the
        // platforms' own cookies of the same name (_twclid, _epik, li_fat_id).
        'msclkid' => ['_axi_msclkid', 90],
        'twclid' => ['_axi_twclid', 90],
        'epik' => ['_axi_epik', 60],
        'li_fat_id' => ['_axi_li_fat_id', 30],
        'sccid' => ['_axi_sccid', 28],
    ];

    /**
     * Cookies the ad platforms' own tags write, read (never written) as the last
     * fallback for a click id that neither the URL nor the AxiTrace cookie carries,
     * exactly as the JavaScript SDK does since 0.24.0. Their lifetime is the
     * platform's own, so no age check applies.
     *
     * - _uetmsclkid: Microsoft UET writes "_uet" + msclkid (a bare msclkid is accepted)
     * - _twclid: the X pixel writes JSON {"twclid": "..."}, the X server-side tag the bare id
     * - _epik, li_fat_id: the bare click id
     */
    private const VENDOR_CLICK_ID_COOKIES = [
        'msclkid' => '_uetmsclkid',
        'twclid' => '_twclid',
        'epik' => '_epik',
        'li_fat_id' => 'li_fat_id',
    ];

    /**
     * Snapchat appends its click id as "ScCid" (case-sensitive); "sccid" is accepted
     * too, and "ScCid" wins when both are present (JavaScript SDK 0.24.0).
     */
    private const SNAPCHAT_URL_PARAM = 'ScCid';

    /**
     * Version prefix of the click-id cookie format written by the JavaScript SDK.
     */
    private const CLICK_ID_COOKIE_VERSION_PREFIX = 'v2|';

    /**
     * Visitor consent states AxiTrace understands, shared by every surface of the
     * product (JavaScript SDK, plugins, Shopify pixel, ingestion API, event worker).
     * Any other value is rejected by withContext() so that an unrecognised state never
     * reaches the server, where the forwarding gate would have to guess what it means.
     */
    public const CONSENT_STATES = ['granted', 'denied', 'unknown'];

    /**
     * @var Config
     */
    private Config $config;

    /**
     * @var HttpClient
     */
    private HttpClient $httpClient;

    /**
     * @var EventsApi
     */
    private EventsApi $eventsApi;

    /**
     * @var string|null
     */
    private ?string $clientId = null;

    /**
     * @var string|null
     */
    private ?string $userId = null;

    /**
     * @var string|null
     */
    private ?string $sessionId = null;

    /**
     * @var bool
     */
    private bool $autoReadCookies;

    /**
     * Client IP address to forward to the API.
     * This should be the end-user's IP address, not the server's IP.
     *
     * @var string|null
     */
    private ?string $clientIp = null;

    /**
     * Client user agent to forward to the API.
     * This should be the end-user's browser user agent, not the SDK's.
     *
     * @var string|null
     */
    private ?string $clientUserAgent = null;

    /**
     * Page URL to use for events without URL (e.g., transactions).
     *
     * @var string|null
     */
    private ?string $pageUrl = null;

    /**
     * Auto-detected attribution parameters from URL ($_GET) and cookies ($_COOKIE).
     * These are automatically applied to all events when autoReadCookies is enabled.
     *
     * @var array<string, string>
     */
    private array $attributionParams = [];

    /**
     * Visitor consent state reported by the integration, applied to every event sent
     * after withContext(). Null means the integration does not report consent, which
     * the server treats as an unknown state.
     *
     * @var string|null
     */
    private ?string $consent = null;

    /**
     * @param Config $config
     * @param GuzzleClient|null $guzzleClient
     */
    public function __construct(Config $config, ?GuzzleClient $guzzleClient = null)
    {
        $this->config = $config;
        $this->httpClient = new HttpClient($config, $guzzleClient);
        $this->eventsApi = new EventsApi($this->httpClient);
        $this->autoReadCookies = true;

        // Auto-detect client IP and user agent from PHP superglobals if available
        $this->autoDetectClientData();
    }

    /**
     * Initialize AxiTrace with a secret key.
     *
     * @param string $secretKey
     * @param array<string, mixed> $options
     * @return self
     * @throws ConfigurationException
     */
    public static function init(string $secretKey, array $options = []): self
    {
        $config = new Config($secretKey, $options);
        return new self($config);
    }

    /**
     * Initialize from environment variables.
     *
     * @param array<string, mixed> $options
     * @return self
     * @throws ConfigurationException
     */
    public static function fromEnvironment(array $options = []): self
    {
        $config = Config::fromEnvironment($options);
        return new self($config);
    }

    /**
     * Set client ID (visitor ID).
     *
     * @param string $clientId
     * @return self
     */
    public function setClientId(string $clientId): self
    {
        $this->clientId = $clientId;
        return $this;
    }

    /**
     * Set user ID.
     *
     * @param string $userId
     * @return self
     */
    public function setUserId(string $userId): self
    {
        $this->userId = $userId;
        return $this;
    }

    /**
     * Set session ID.
     *
     * @param string $sessionId
     * @return self
     */
    public function setSessionId(string $sessionId): self
    {
        $this->sessionId = $sessionId;
        return $this;
    }

    /**
     * Disable automatic cookie reading.
     *
     * @return self
     */
    public function disableAutoReadCookies(): self
    {
        $this->autoReadCookies = false;
        return $this;
    }

    /**
     * Enable automatic cookie reading.
     *
     * @return self
     */
    public function enableAutoReadCookies(): self
    {
        $this->autoReadCookies = true;
        return $this;
    }

    /**
     * Set client IP address to forward to the API.
     * IMPORTANT: For server-side events (like transactions), this should be
     * the end-user's IP address, not your server's IP.
     *
     * @param string $clientIp
     * @return self
     */
    public function setClientIp(string $clientIp): self
    {
        $this->clientIp = $clientIp;
        return $this;
    }

    /**
     * Get the client IP address that will be forwarded.
     *
     * @return string|null
     */
    public function getClientIp(): ?string
    {
        return $this->clientIp;
    }

    /**
     * Set client user agent to forward to the API.
     * IMPORTANT: For server-side events (like transactions), this should be
     * the end-user's browser user agent, not a server-side default.
     *
     * @param string $clientUserAgent
     * @return self
     */
    public function setClientUserAgent(string $clientUserAgent): self
    {
        $this->clientUserAgent = $clientUserAgent;
        return $this;
    }

    /**
     * Get the client user agent that will be forwarded.
     *
     * @return string|null
     */
    public function getClientUserAgent(): ?string
    {
        return $this->clientUserAgent;
    }

    /**
     * Apply the identifiers needed to send events from outside a web request
     * (queue worker, cron job, webhook handler, CLI script).
     *
     * WHY THIS IS REQUIRED: transaction() and friends resolve the visitor via
     * getVisitorId()/getSessionId(), which fall back to reading $_COOKIE through
     * CookieHelper. Outside a web request $_COOKIE is empty, so without this call the
     * event is still accepted by the API (HTTP 200) but ships with NO client identifier,
     * NO session ID, and a server IP/user agent instead of the visitor's - the conversion
     * is then silently unattributed with no error anywhere. Call this before track()/
     * transaction()/etc. whenever you are not inside the original HTTP request that
     * produced the event (e.g. a "send transaction after payment webhook" job).
     *
     * @param array<string, string|null> $context Recognized keys, all optional:
     *   - 'clientId' or 'customId': the visitor ID normally read from the vt_vid cookie
     *   - 'sessionId': the session ID normally read from the vt_sid cookie
     *   - 'ip': the end-user's IP address (NOT your server's IP)
     *   - 'userAgent': the end-user's browser user agent (NOT a server-side default)
     *   - 'consent': the visitor's marketing consent state, one of 'granted', 'denied'
     *     or 'unknown'. It travels as params.consent on every event sent afterwards.
     *     Pass 'denied' for a visitor who refused marketing cookies: the purchase is
     *     still recorded in your AxiTrace reports, but it is stripped of ad identifiers
     *     and never forwarded to an ad platform. Omit the key when your integration
     *     cannot tell, which the server treats as an unknown state.
     * @return self
     * @throws ValidationException If 'consent' is present but is not one of the three
     *     states AxiTrace understands.
     *
     * @example
     * // Inside a queue job processing a payment webhook, using visitor data captured
     * // at checkout time and stored alongside the order:
     * $axiTrace->withContext([
     *     'clientId' => $order->getVisitorId(),   // from vt_vid, captured client-side
     *     'sessionId' => $order->getSessionId(),  // from vt_sid, captured client-side
     *     'ip' => $order->getCustomerIp(),
     *     'userAgent' => $order->getCustomerUserAgent(),
     * ])->transaction($orderId, $revenue, $value, $currency, $paymentMethod, $products);
     */
    public function withContext(array $context): self
    {
        // Validated first so an invalid consent value leaves the instance untouched
        // rather than half-applied.
        $consent = null;
        if (array_key_exists('consent', $context) && $context['consent'] !== null) {
            $consent = self::normalizeConsent($context['consent']);
        }

        $clientId = $context['clientId'] ?? $context['customId'] ?? null;
        if (is_string($clientId) && $clientId !== '') {
            $this->setClientId($clientId);
        }

        if (isset($context['sessionId']) && is_string($context['sessionId']) && $context['sessionId'] !== '') {
            $this->setSessionId($context['sessionId']);
        }

        if (isset($context['ip']) && is_string($context['ip']) && $context['ip'] !== '') {
            $this->setClientIp($context['ip']);
        }

        if (isset($context['userAgent']) && is_string($context['userAgent']) && $context['userAgent'] !== '') {
            $this->setClientUserAgent($context['userAgent']);
        }

        if ($consent !== null) {
            $this->consent = $consent;
        }

        return $this;
    }

    /**
     * Validate a consent value coming from an integration.
     *
     * A typo or a made-up state must fail loudly here rather than travel to the server,
     * where it would be dropped without a word and the merchant would never learn that
     * their consent signal is not reaching AxiTrace.
     *
     * @param mixed $consent
     * @return string
     * @throws ValidationException
     */
    private static function normalizeConsent($consent): string
    {
        if (is_string($consent) && in_array($consent, self::CONSENT_STATES, true)) {
            return $consent;
        }

        throw new ValidationException(
            sprintf(
                'Invalid consent state %s. Use one of: %s.',
                is_string($consent) ? sprintf('"%s"', $consent) : gettype($consent),
                implode(', ', self::CONSENT_STATES)
            ),
            400,
            null,
            ['field' => 'consent']
        );
    }

    /**
     * Set the page URL for events without URL (e.g., server-side transactions).
     * IMPORTANT: This URL should match a domain verified in your Facebook pixel settings.
     *
     * @param string $pageUrl
     * @return self
     * @throws \InvalidArgumentException If the URL is not valid
     */
    public function setPageUrl(string $pageUrl): self
    {
        // Validate URL to prevent malformed data being sent to Facebook CAPI
        if (!filter_var($pageUrl, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('Invalid page URL: ' . $pageUrl);
        }
        $this->pageUrl = $pageUrl;
        return $this;
    }

    /**
     * Get the page URL.
     *
     * @return string|null
     */
    public function getPageUrl(): ?string
    {
        return $this->pageUrl;
    }

    /**
     * Auto-detect client IP and user agent from PHP superglobals.
     * This is called automatically on construction but can be disabled.
     *
     * @return self
     */
    public function autoDetectClientData(): self
    {
        // Auto-detect IP from various headers (in order of priority)
        if ($this->clientIp === null) {
            $ipHeaders = [
                'HTTP_CF_CONNECTING_IP',     // Cloudflare
                'HTTP_X_FORWARDED_FOR',      // Standard proxy header
                'HTTP_X_REAL_IP',            // Nginx
                'HTTP_CLIENT_IP',            // Some proxies
                'HTTP_X_CLIENT_IP',          // Some proxies
                'REMOTE_ADDR',               // Direct connection
            ];

            foreach ($ipHeaders as $header) {
                if (!empty($_SERVER[$header])) {
                    // For X-Forwarded-For, take the first IP (client IP)
                    $ip = $_SERVER[$header];
                    if (strpos($ip, ',') !== false) {
                        $ips = array_map('trim', explode(',', $ip));
                        $ip = $ips[0]; // First IP is the client
                    }
                    if ($this->isValidIp($ip)) {
                        $this->clientIp = $ip;
                        break;
                    }
                }
            }
        }

        // Auto-detect user agent
        if ($this->clientUserAgent === null && !empty($_SERVER['HTTP_USER_AGENT'])) {
            $this->clientUserAgent = $_SERVER['HTTP_USER_AGENT'];
        }

        // Auto-detect page URL from referer or current URL
        if ($this->pageUrl === null) {
            // Try HTTP_REFERER first (for API calls from a web page)
            // SECURITY: Validate URL to prevent malformed data being sent to Facebook CAPI
            if (!empty($_SERVER['HTTP_REFERER']) && filter_var($_SERVER['HTTP_REFERER'], FILTER_VALIDATE_URL)) {
                $this->pageUrl = $_SERVER['HTTP_REFERER'];
            }
            // Try to construct from REQUEST_URI
            elseif (!empty($_SERVER['HTTP_HOST']) && !empty($_SERVER['REQUEST_URI'])) {
                $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $constructedUrl = $scheme . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
                // Validate the constructed URL
                if (filter_var($constructedUrl, FILTER_VALIDATE_URL)) {
                    $this->pageUrl = $constructedUrl;
                }
            }
        }

        // Auto-detect attribution parameters from URL ($_GET) and cookies ($_COOKIE)
        // CRITICAL: This captures fbclid, utm_source, _fbp, _fbc, etc. when JS SDK fails
        // to send PageView (e.g., in Facebook In-App Browser WebView)
        $this->autoDetectAttribution();

        return $this;
    }

    /**
     * Auto-detect attribution parameters from URL ($_GET) and cookies ($_COOKIE).
     *
     * This method captures tracking parameters for server-side events when the
     * JavaScript SDK fails to send PageView (e.g., in Facebook In-App Browser WebView,
     * network issues, or slow SDK loading).
     *
     * CRITICAL FOR FACEBOOK CAPI:
     * - fbclid improves Event Match Quality by capturing the click ID from URL
     * - _fbp (fbp) improves matching by ~36% (browser ID)
     * - _fbc (fbc) contains the click attribution data
     *
     * SECURITY:
     * - All values are sanitized to prevent injection attacks
     * - Control characters are stripped
     * - Values are truncated to prevent memory exhaustion
     * - Facebook cookies are validated for correct format
     *
     * @return self
     */
    public function autoDetectAttribution(): self
    {
        // Maximum reasonable length for attribution parameters (security: prevent memory exhaustion)
        $maxLength = 500;

        // Extract URL parameters (fbclid, utm_source, gclid, etc.)
        foreach (self::ATTRIBUTION_URL_PARAMS as $param) {
            if (isset($_GET[$param]) && $_GET[$param] !== '') {
                $sanitized = $this->sanitizeAttributionValue((string) $_GET[$param], $maxLength);
                if ($sanitized !== '') {
                    $this->attributionParams[$param] = $sanitized;
                }
            }
        }

        if (isset($_GET[self::SNAPCHAT_URL_PARAM]) && is_string($_GET[self::SNAPCHAT_URL_PARAM])) {
            $sanitized = $this->sanitizeAttributionValue($_GET[self::SNAPCHAT_URL_PARAM], $maxLength);
            if ($sanitized !== '') {
                $this->attributionParams['sccid'] = $sanitized;
            }
        }

        // Fall back to the click ids the JavaScript SDK persisted in first-party
        // cookies (_ttclid, _gclid, ...). The URL value read above takes precedence.
        foreach (self::PERSISTED_CLICK_ID_COOKIES as $param => [$cookieName, $maxAgeDays]) {
            if (isset($this->attributionParams[$param])) {
                continue;
            }

            if (!isset($_COOKIE[$cookieName]) || !is_string($_COOKIE[$cookieName])) {
                continue;
            }

            $clickId = $this->parseClickIdCookie($_COOKIE[$cookieName], $maxAgeDays, $maxLength);
            if ($clickId !== null) {
                $this->attributionParams[$param] = $clickId;
            }
        }

        // Last resort: the click id in the platform's own cookie.
        foreach (self::VENDOR_CLICK_ID_COOKIES as $param => $cookieName) {
            if (isset($this->attributionParams[$param])) {
                continue;
            }

            if (!isset($_COOKIE[$cookieName]) || !is_string($_COOKIE[$cookieName])) {
                continue;
            }

            $clickId = $this->readVendorClickId($cookieName, $_COOKIE[$cookieName], $maxLength);
            if ($clickId !== null) {
                $this->attributionParams[$param] = $clickId;
            }
        }

        // Extract attribution cookies (_fbp, _fbc, _ttp, _ga, _rdt_uuid, __obref)
        foreach (self::ATTRIBUTION_COOKIES as $cookieName) {
            if (isset($_COOKIE[$cookieName]) && $_COOKIE[$cookieName] !== '') {
                // Remove underscore prefix for param names (ingestion API expects fbp, not _fbp)
                $paramName = ltrim($cookieName, '_');

                // Don't override if already set (URL param takes precedence)
                if (isset($this->attributionParams[$paramName])) {
                    continue;
                }

                $value = (string) $_COOKIE[$cookieName];

                // Validate Facebook cookie format (fb.X.TIMESTAMP.VALUE)
                if (($paramName === 'fbp' || $paramName === 'fbc') && !$this->isValidFacebookCookie($value)) {
                    continue;
                }

                $sanitized = $this->sanitizeAttributionValue($value, $maxLength);
                if ($sanitized !== '') {
                    $this->attributionParams[$paramName] = $sanitized;
                }
            }
        }

        return $this;
    }

    /**
     * Sanitize attribution parameter value.
     *
     * SECURITY: Prevents injection of control characters and excessively long strings.
     *
     * @param string $value Raw value from URL or cookie
     * @param int $maxLength Maximum allowed length
     * @return string Sanitized value
     */
    private function sanitizeAttributionValue(string $value, int $maxLength): string
    {
        // Limit length to prevent memory exhaustion
        $value = substr($value, 0, $maxLength);

        // Remove control characters (0x00-0x1F and 0x7F) but keep printable chars
        $value = preg_replace('/[\x00-\x1F\x7F]/', '', $value);

        return trim($value ?? '');
    }

    /**
     * Read the click id out of an ad platform's own cookie (VENDOR_CLICK_ID_COOKIES).
     *
     * Mirrors the JavaScript SDK's readVendorClickId(): "_uet" is stripped from
     * _uetmsclkid, the twclid key is taken from a JSON _twclid, and a value that is
     * empty or longer than $maxLength is rejected rather than truncated.
     */
    private function readVendorClickId(string $cookieName, string $raw, int $maxLength): ?string
    {
        $value = trim($raw);

        if ($cookieName === '_uetmsclkid' && strpos($value, '_uet') === 0) {
            $value = substr($value, 4);
        } elseif ($cookieName === '_twclid' && strpos($value, '{') === 0) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) && is_string($decoded['twclid'] ?? null) ? trim($decoded['twclid']) : '';
        }

        if ($value === '' || strlen($value) > $maxLength) {
            return null;
        }

        $clickId = $this->sanitizeAttributionValue($value, $maxLength);

        return $clickId !== '' ? $clickId : null;
    }

    /**
     * Read the click id out of a cookie written by the JavaScript SDK.
     *
     * Format: "v2|<firstSeenMs>|<clickId>", where firstSeenMs is the time the click was
     * first seen. Mirrors the JavaScript SDK's own read (getClickIdCookie): an unversioned
     * value, a missing or non-numeric timestamp, an empty click id and a click older than
     * $maxAgeDays all yield null, so the server never replays a click the browser would
     * no longer send.
     *
     * @param string $raw Cookie value as PHP decoded it into $_COOKIE
     * @param int $maxAgeDays Maximum age of the click, counted from firstSeenMs
     * @param int $maxLength Maximum length of the sanitized click id
     * @return string|null The click id, or null when the cookie is unusable
     */
    private function parseClickIdCookie(string $raw, int $maxAgeDays, int $maxLength): ?string
    {
        if (strpos($raw, self::CLICK_ID_COOKIE_VERSION_PREFIX) !== 0) {
            return null;
        }

        $parts = explode('|', $raw, 3);
        if (count($parts) !== 3 || !preg_match('/^\d{1,15}$/', $parts[1])) {
            return null;
        }

        $firstSeenMs = (int) $parts[1];
        if ($firstSeenMs <= 0) {
            return null;
        }

        $nowMs = (int) floor(microtime(true) * 1000);
        if ($nowMs - $firstSeenMs > $maxAgeDays * 86400000) {
            return null;
        }

        $clickId = $this->sanitizeAttributionValue($parts[2], $maxLength);

        return $clickId !== '' ? $clickId : null;
    }

    /**
     * Validate Facebook cookie format (_fbp or _fbc).
     *
     * Format: fb.X.TIMESTAMP.VALUE
     * - _fbp: fb.1.1558571054389.1098115397
     * - _fbc: fb.1.1554763741205.AbCdEfGhIjKl...
     *
     * @param string $value Cookie value
     * @return bool True if valid format
     */
    private function isValidFacebookCookie(string $value): bool
    {
        return (bool) preg_match('/^fb\.\d+\.\d+\..+$/', $value);
    }

    /**
     * The 'recorded_at' transaction param as a date: a \\DateTimeInterface as is, or an
     * ISO 8601 string. Anything else fails here, before any request, instead of being
     * sent and silently replaced by the server's clock.
     *
     * @param mixed $value
     * @return \DateTimeInterface
     * @throws ValidationException
     */
    private static function toRecordedAt($value): \DateTimeInterface
    {
        return self::toDateTime($value, 'recorded_at');
    }

    /**
     * A date param: a \\DateTimeInterface as is, or an ISO 8601 string.
     *
     * @param mixed $value
     * @param string $field Param name used in the error message
     * @return \DateTimeInterface
     * @throws ValidationException
     */
    private static function toDateTime($value, string $field): \DateTimeInterface
    {
        if ($value instanceof \DateTimeInterface) {
            return $value;
        }

        if (is_string($value)) {
            try {
                return new \DateTimeImmutable($value);
            } catch (\Exception $e) {
                // Reported below with the expected format.
            }
        }

        throw new ValidationException(
            sprintf(
                'Invalid %s: expected a DateTimeInterface or an ISO 8601 string '
                . '(e.g. "2026-09-17T12:05:00+02:00"), got %s.',
                $field,
                is_string($value) ? json_encode($value) : gettype($value)
            ),
            400
        );
    }

    /**
     * Read the first non-empty string among $keys out of $params and remove every alias
     * from the array, so a consumed match key is never also forwarded as a generic event
     * param (where the ingestion API would ignore it).
     *
     * @param array<string, mixed> $params Modified in place.
     * @param array<int, string> $keys Aliases in priority order.
     * @return string|null
     */
    private static function pullClientField(array &$params, array $keys): ?string
    {
        $found = null;

        foreach ($keys as $key) {
            if (!array_key_exists($key, $params)) {
                continue;
            }

            $value = $params[$key];
            unset($params[$key]);

            if ($found === null && is_scalar($value)) {
                $trimmed = trim((string) $value);
                if ($trimmed !== '') {
                    $found = $trimmed;
                }
            }
        }

        return $found;
    }

    /**
     * Manually set attribution parameters.
     * Use this when you want to pass attribution data from a framework Request object
     * (e.g., Symfony, Laravel) instead of using PHP superglobals.
     *
     * SECURITY: All values are sanitized before storing.
     *
     * @param array<string, string> $params Attribution parameters (fbclid, utm_source, fbp, etc.)
     * @return self
     */
    public function setAttributionParams(array $params): self
    {
        $maxLength = 500;

        // Sanitize all incoming parameters
        $sanitizedParams = [];
        foreach ($params as $key => $value) {
            if (!is_string($key) || $value === null || $value === '') {
                continue;
            }

            // Validate Facebook cookies if they're being set
            if (($key === 'fbp' || $key === 'fbc') && !$this->isValidFacebookCookie((string) $value)) {
                continue;
            }

            $sanitized = $this->sanitizeAttributionValue((string) $value, $maxLength);
            if ($sanitized !== '') {
                $sanitizedParams[$key] = $sanitized;
            }
        }

        $this->attributionParams = array_merge($this->attributionParams, $sanitizedParams);
        return $this;
    }

    /**
     * Get auto-detected attribution parameters.
     *
     * @return array<string, string>
     */
    public function getAttributionParams(): array
    {
        return $this->attributionParams;
    }

    /**
     * Disable auto-detection of client data.
     * Call this if you want to manually set client IP/user agent.
     *
     * @return self
     */
    public function clearClientData(): self
    {
        $this->clientIp = null;
        $this->clientUserAgent = null;
        $this->pageUrl = null;
        return $this;
    }

    /**
     * Check if an IP address is valid.
     *
     * @param string $ip
     * @return bool
     */
    private function isValidIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    /**
     * Get visitor ID from cookie.
     *
     * @return string|null
     */
    public function getVisitorId(): ?string
    {
        return $this->clientId ?? CookieHelper::getVisitorId();
    }

    /**
     * Get session ID from cookie.
     *
     * @return string|null
     */
    public function getSessionId(): ?string
    {
        return $this->sessionId ?? CookieHelper::getSessionId();
    }

    /**
     * Get user ID from cookie.
     *
     * @return string|null
     */
    public function getUserIdFromCookie(): ?string
    {
        return CookieHelper::getUserId();
    }

    /**
     * Track a generic event.
     *
     * @param EventInterface $event
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function track(EventInterface $event): Response
    {
        $this->applyIdentifiers($event);
        $this->syncClientDataToHttpClient();

        // Set page URL on event if not already set and we have one
        if ($this->pageUrl !== null && method_exists($event, 'setUrl') && method_exists($event, 'getUrl')) {
            if (empty($event->getUrl())) {
                $event->setUrl($this->pageUrl);
            }
        }

        return $this->eventsApi->send($event);
    }

    /**
     * Sync client data (IP, user agent) to the HTTP client.
     * This ensures the ingestion API receives the real client data.
     *
     * @return void
     */
    private function syncClientDataToHttpClient(): void
    {
        $this->httpClient->setClientIp($this->clientIp);
        $this->httpClient->setClientUserAgent($this->clientUserAgent);
    }

    /**
     * Track page view.
     *
     * @param string $url
     * @param array<string, mixed> $params
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function pageView(string $url, array $params = []): Response
    {
        $event = new PageViewEvent($url);

        if (isset($params['title'])) {
            $event->setTitle($params['title']);
            unset($params['title']);
        }

        if (isset($params['referrer'])) {
            $event->setReferrer($params['referrer']);
            unset($params['referrer']);
        }

        if (!empty($params)) {
            $event->setParams($params);
        }

        return $this->track($event);
    }

    /**
     * Track product view.
     *
     * @param Product|array<string, mixed> $product
     * @param array<string, mixed> $params
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function productView($product, array $params = []): Response
    {
        if (is_array($product)) {
            $product = Product::fromArray($product);
        }

        $event = new ProductViewEvent($product);

        if (!empty($params)) {
            $event->setParams($params);
        }

        return $this->track($event);
    }

    /**
     * Track add to cart.
     *
     * @param float $value
     * @param string $currency
     * @param array<array<string, mixed>|Product> $items
     * @param array<string, mixed> $params
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function addToCart(float $value, string $currency, array $items, array $params = []): Response
    {
        $event = new AddToCartEvent($currency, $value);
        $event->setItems($items);

        if (!empty($params)) {
            $event->setParams($params);
        }

        return $this->track($event);
    }

    /**
     * Track remove from cart.
     *
     * @param float $value
     * @param string $currency
     * @param array<array<string, mixed>|Product> $items
     * @param array<string, mixed> $params
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function removeFromCart(float $value, string $currency, array $items, array $params = []): Response
    {
        $event = new RemoveFromCartEvent($currency, $value);
        $event->setItems($items);

        if (!empty($params)) {
            $event->setParams($params);
        }

        return $this->track($event);
    }

    /**
     * Track begin checkout.
     *
     * @param float $value
     * @param string $currency
     * @param array<array<string, mixed>|Product> $items
     * @param array<string, mixed> $params
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function beginCheckout(float $value, string $currency, array $items, array $params = []): Response
    {
        $event = new BeginCheckoutEvent($currency, $value);
        $event->setItems($items);

        if (isset($params['coupon'])) {
            $event->setCoupon($params['coupon']);
            unset($params['coupon']);
        }

        if (!empty($params)) {
            $event->setParams($params);
        }

        return $this->track($event);
    }

    /**
     * Track add payment info.
     *
     * @param float $value
     * @param string $currency
     * @param array<array<string, mixed>|Product> $items
     * @param array<string, mixed> $params
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function addPaymentInfo(float $value, string $currency, array $items, array $params = []): Response
    {
        $event = new AddPaymentInfoEvent($currency, $value);
        $event->setItems($items);

        if (isset($params['payment_type'])) {
            $event->setPaymentType($params['payment_type']);
            unset($params['payment_type']);
        }

        if (isset($params['coupon'])) {
            $event->setCoupon($params['coupon']);
            unset($params['coupon']);
        }

        if (!empty($params)) {
            $event->setParams($params);
        }

        return $this->track($event);
    }

    /**
     * Track add shipping info.
     *
     * @param float $value
     * @param string $currency
     * @param array<array<string, mixed>|Product> $items
     * @param array<string, mixed> $params
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function addShippingInfo(float $value, string $currency, array $items, array $params = []): Response
    {
        $event = new AddShippingInfoEvent($currency, $value);
        $event->setItems($items);

        if (isset($params['shipping_tier'])) {
            $event->setShippingTier($params['shipping_tier']);
            unset($params['shipping_tier']);
        }

        if (isset($params['coupon'])) {
            $event->setCoupon($params['coupon']);
            unset($params['coupon']);
        }

        if (!empty($params)) {
            $event->setParams($params);
        }

        return $this->track($event);
    }

    /**
     * Track transaction (purchase).
     *
     * @param string $orderId
     * @param float $revenue
     * @param float $value
     * @param string $currency
     * @param string $paymentMethod
     * @param array<array<string, mixed>|\AxiTrace\Model\Product> $products
     * @param array<string, mixed> $params Recognized keys (all optional): 'source', 'email',
     *   'phone', 'first_name', 'last_name', 'city', 'state', 'zip', 'country',
     *   'discount_amount' + 'discount_currency', 'metadata', 'fbp', 'fbc', and
     *   'event_salt'/'eventSalt' - set this to your orderId (or another value stable across
     *   retries) so a retried call does not create a duplicate transaction; /v1/transaction
     *   performs NO server-side dedup, eventSalt is the only guard.
     *   'recorded_at'/'recordedAt' - when the order was placed, as a \\DateTimeInterface or an
     *   ISO 8601 string; set it when sending later than the purchase (queue, cron re-drive,
     *   backfill) so the order is dated correctly. Any remaining keys are
     *   forwarded as event params (e.g. attribution data). This parameter is fully
     *   backward-compatible: existing calls that omit it, or that don't set 'event_salt',
     *   behave exactly as before.
     *
     *   The buyer identity keys ('phone' and the name/address group) are match keys, not
     *   reporting fields: Meta CAPI hashes them into fn/ln/ct/st/zp/country and TikTok into
     *   first_name/last_name/city/state/zip_code/country. Pass plain text; if your shop
     *   holds a billing address, sending it is the single largest available improvement to
     *   Purchase Event Match Quality. camelCase spellings (firstName, lastName, postalCode,
     *   zipCode) are accepted too.
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function transaction(
        string $orderId,
        float $revenue,
        float $value,
        string $currency,
        string $paymentMethod,
        array $products,
        array $params = []
    ): Response {
        // Merge auto-detected attribution params with user-provided params
        // User-provided params have higher priority (override auto-detected)
        // CRITICAL: This ensures server-side attribution when JS SDK PageView fails
        // NOTE: Attribution is applied regardless of autoReadCookies flag - it's from URL params, not cookies
        if (!empty($this->attributionParams)) {
            $params = array_merge($this->attributionParams, $params);
        }

        $source = $params['source'] ?? TransactionEvent::SOURCE_WEB_DESKTOP;
        unset($params['source']);

        $event = TransactionEvent::create(
            $orderId,
            $revenue,
            $value,
            $currency,
            $paymentMethod,
            $source
        );

        $event->setProducts($products);

        // Event salt for client-side deduplication (recommended: use orderId).
        // /v1/transaction performs NO server-side dedup, so this is the only guard against
        // a retried call creating a duplicate transaction. Accepts either key so callers
        // coming from the snake_case param convention used elsewhere in this method, or from
        // TransactionEvent's own camelCase setEventSalt(), both feel natural.
        $eventSalt = $params['event_salt'] ?? $params['eventSalt'] ?? null;
        unset($params['event_salt'], $params['eventSalt']);
        if ($eventSalt !== null && $eventSalt !== '') {
            $event->setEventSalt((string) $eventSalt);
        }

        // When the order was placed, for a transaction sent later than it happened.
        $recordedAt = $params['recorded_at'] ?? $params['recordedAt'] ?? null;
        unset($params['recorded_at'], $params['recordedAt']);
        if ($recordedAt !== null && $recordedAt !== '') {
            $event->setRecordedAt(self::toRecordedAt($recordedAt));
        }

        // Set client identity from cookies (CRITICAL: This links PHP SDK events to JS SDK profile)
        $clientId = $this->getVisitorId();
        if ($clientId !== null) {
            $event->setClientCustomId($clientId);
        }

        $this->applyUserId($event);

        // Set session ID from cookie (CRITICAL: This enables profile matching across SDKs)
        $sessionId = $this->getSessionId();
        if ($sessionId !== null) {
            $event->setSessionId($sessionId);
        }

        if (isset($params['email'])) {
            $event->setClientEmail($params['email']);
            unset($params['email']);
        }

        // Buyer identity match keys. Consumed here rather than forwarded as generic event
        // params, because the ingestion API reads them off the transaction's client object.
        $phone = self::pullClientField($params, ['phone']);
        if ($phone !== null) {
            $event->setClientPhone($phone);
        }

        $event->setClientAddress(
            self::pullClientField($params, ['first_name', 'firstName']),
            self::pullClientField($params, ['last_name', 'lastName']),
            self::pullClientField($params, ['city']),
            self::pullClientField($params, ['state', 'province', 'region']),
            self::pullClientField($params, ['zip', 'zipCode', 'postal_code', 'postalCode']),
            self::pullClientField($params, ['country'])
        );

        if (isset($params['discount_amount']) && isset($params['discount_currency'])) {
            $event->setDiscountAmount(new Money($params['discount_amount'], $params['discount_currency']));
            unset($params['discount_amount'], $params['discount_currency']);
        }

        if (isset($params['metadata'])) {
            $event->setMetadata($params['metadata']);
            unset($params['metadata']);
        }

        // Promote Facebook identifiers to the dedicated TransactionEvent fields.
        // The ingestion API maps only the root-level fbp/fbc keys of the
        // transaction payload to Facebook CAPI matching - values left inside the
        // generic params object are not read for these fields. Explicit values
        // passed via $params win; cookie auto-read acts as a fallback.
        $fbp = isset($params['fbp']) && is_string($params['fbp']) && $this->isValidFacebookCookie($params['fbp'])
            ? $params['fbp']
            : null;
        $fbc = isset($params['fbc']) && is_string($params['fbc']) && $this->isValidFacebookCookie($params['fbc'])
            ? $params['fbc']
            : null;
        unset($params['fbp'], $params['fbc']);

        if ($this->autoReadCookies) {
            $fbp = $fbp ?? CookieHelper::getFbp();
            $fbc = $fbc ?? CookieHelper::getFbc();
        }

        if ($fbp !== null) {
            $event->setFbp($fbp);
        }

        if ($fbc !== null) {
            $event->setFbc($fbc);
        }

        // Apply remaining params (attribution data like fbclid, utm_source, etc.)
        // CRITICAL: This enables server-side attribution when JS SDK PageView fails
        if (!empty($params)) {
            $event->setParams($params);
        }

        // Apply page URL for event_source_url in Facebook CAPI
        if ($this->pageUrl !== null && method_exists($event, 'setUrl')) {
            $event->setUrl($this->pageUrl);
        }

        $this->applyConsent($event);

        // Sync client data and send event
        $this->syncClientDataToHttpClient();

        return $this->eventsApi->send($event);
    }

    /**
     * Send a refund or cancellation of an order sent earlier with transaction().
     *
     * Posts to /v1/refund with the secret key. A refund reduces the order's profit and
     * POAS in AxiTrace; revenue and ROAS reports are not changed. The endpoint
     * deduplicates on $refundId, so retrying with the same id records the refund once.
     *
     * @param string $orderId The orderId the transaction was sent with
     * @param string $refundId Your id of this refund (e.g. the credit memo number)
     * @param float $amount The total refunded to the buyer
     * @param string $currency ISO 4217 code of the original transaction
     * @param array<int, array<string, mixed>> $lines Refunded lines, each with "sku" and/or
     *   "externalId", "quantity" and "amount"; empty for a refund that returns no products
     * @param array<string, mixed> $params Recognized keys (all optional):
     *   'refunded_at'/'refundedAt' - a \DateTimeInterface or an ISO 8601 string (default now);
     *   'is_cancellation'/'isCancellation' - true when the order was cancelled.
     *   Any other key throws ValidationException: a refund carries no free-form params.
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function refund(
        string $orderId,
        string $refundId,
        float $amount,
        string $currency,
        array $lines = [],
        array $params = []
    ): Response {
        $refundedAt = $params['refunded_at'] ?? $params['refundedAt'] ?? null;
        $isCancellation = $params['is_cancellation'] ?? $params['isCancellation'] ?? false;
        unset($params['refunded_at'], $params['refundedAt'], $params['is_cancellation'], $params['isCancellation']);

        if ($params !== []) {
            throw new ValidationException(
                sprintf(
                    'Unknown refund params: %s. Accepted: refunded_at, is_cancellation.',
                    implode(', ', array_map('strval', array_keys($params)))
                ),
                400
            );
        }

        $event = new RefundEvent(
            $orderId,
            $refundId,
            $amount,
            $currency,
            $refundedAt !== null && $refundedAt !== '' ? self::toDateTime($refundedAt, 'refunded_at') : null
        );
        $event->setCancellation((bool) $isCancellation);
        $event->setLines($lines);

        return $this->eventsApi->send($event);
    }

    /**
     * Track subscription.
     *
     * Besides subscription_type, $params may carry "eventSalt" (retry identity),
     * "products" (lines in the transaction product shape; invalid lines are dropped),
     * "value" with "currency" and "message" (the visitor's inquiry text, a string);
     * everything else is sent as params.
     *
     * @param string $email
     * @param array<string, mixed> $params
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function subscribe(string $email, array $params = []): Response
    {
        $event = new SubscribeEvent($email);

        if (isset($params['subscription_type'])) {
            $event->setSubscriptionType($params['subscription_type']);
            unset($params['subscription_type']);
        }

        $eventSalt = self::pullEventSalt($params);
        if ($eventSalt !== null) {
            $event->setEventSalt($eventSalt);
        }

        $products = self::pullLeadProducts($params);
        if ($products !== null) {
            $event->setProducts($products);
        }

        $value = self::pullLeadValue($params);
        if ($value !== null) {
            $event->setValue($value[0], $value[1]);
        }

        $message = self::pullLeadMessage($params);
        if ($message !== null) {
            $event->setMessage($message);
        }

        if (!empty($params)) {
            $event->setParams($params);
        }

        return $this->track($event);
    }

    /**
     * Track start trial.
     *
     * Besides the trial fields, $params may carry "eventSalt" (retry identity),
     * "products" (lines in the transaction product shape; invalid lines are dropped) and
     * "message" (the visitor's inquiry text, a string).
     * The trial value stays trial_value with trial_currency.
     *
     * @param string $planName
     * @param array<string, mixed> $params
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function startTrial(string $planName, array $params = []): Response
    {
        $event = new StartTrialEvent($planName);

        if (isset($params['trial_period_days'])) {
            $event->setTrialPeriodDays((int) $params['trial_period_days']);
            unset($params['trial_period_days']);
        }

        if (isset($params['trial_value']) && isset($params['trial_currency'])) {
            $event->setTrialValue((float) $params['trial_value'], $params['trial_currency']);
            unset($params['trial_value'], $params['trial_currency']);
        }

        if (isset($params['predicted_ltv'])) {
            $event->setPredictedLtv((float) $params['predicted_ltv']);
            unset($params['predicted_ltv']);
        }

        if (isset($params['email'])) {
            $event->setEmail($params['email']);
            unset($params['email']);
        }

        $eventSalt = self::pullEventSalt($params);
        if ($eventSalt !== null) {
            $event->setEventSalt($eventSalt);
        }

        $products = self::pullLeadProducts($params);
        if ($products !== null) {
            $event->setProducts($products);
        }

        $message = self::pullLeadMessage($params);
        if ($message !== null) {
            $event->setMessage($message);
        }

        if (!empty($params)) {
            $event->setParams($params);
        }

        return $this->track($event);
    }

    /**
     * Track search.
     *
     * @param string $searchTerm
     * @param array<string, mixed> $params
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function search(string $searchTerm, array $params = []): Response
    {
        $event = new SearchEvent($searchTerm);

        if (isset($params['results_count'])) {
            $event->setResultsCount((int) $params['results_count']);
            unset($params['results_count']);
        }

        if (isset($params['category'])) {
            $event->setCategory($params['category']);
            unset($params['category']);
        }

        if (isset($params['filters'])) {
            $event->setFilters($params['filters']);
            unset($params['filters']);
        }

        if (isset($params['sort_by'])) {
            $event->setSortBy($params['sort_by']);
            unset($params['sort_by']);
        }

        if (isset($params['page'])) {
            $event->setPage((int) $params['page']);
            unset($params['page']);
        }

        if (!empty($params)) {
            $event->setParams($params);
        }

        return $this->track($event);
    }

    /**
     * Track form submit.
     *
     * $params may carry "eventSalt" (retry identity), "products" (lines in the transaction
     * product shape; invalid lines are dropped), "value" with "currency" and "message"
     * (the visitor's inquiry text, a string, sent as the root message); everything else is
     * sent as params. $formData is sent as it is: a form field called "message" stays a
     * form field.
     *
     * @param string $label
     * @param array<string, mixed> $formData
     * @param array<string, mixed> $params
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function formSubmit(string $label, array $formData, array $params = []): Response
    {
        // Merge auto-detected attribution params with user-provided params
        // CRITICAL: This ensures server-side attribution when JS SDK PageView fails
        // NOTE: Attribution is applied regardless of autoReadCookies flag - it's from URL params, not cookies
        if (!empty($this->attributionParams)) {
            $params = array_merge($this->attributionParams, $params);
        }

        $event = new FormSubmitEvent($label);
        $event->setFormParams($formData);

        $eventSalt = self::pullEventSalt($params);
        if ($eventSalt !== null) {
            $event->setEventSalt($eventSalt);
        }

        $products = self::pullLeadProducts($params);
        if ($products !== null) {
            $event->setProducts($products);
        }

        $value = self::pullLeadValue($params);
        if ($value !== null) {
            $event->setValue($value[0], $value[1]);
        }

        $message = self::pullLeadMessage($params);
        if ($message !== null) {
            $event->setMessage($message);
        }

        // Set client identity
        $clientId = $this->getVisitorId();
        if ($clientId !== null) {
            $event->setClientCustomId($clientId);
        }

        if (isset($formData['email'])) {
            $event->setClientEmail($formData['email']);
        }

        $this->applyUserId($event);

        $sessionId = $this->getSessionId();
        if ($sessionId !== null) {
            $event->setSessionId($sessionId);
        }

        if (!empty($params)) {
            $event->setParams($params);
        }

        // Apply page URL for event_source_url in Facebook CAPI
        if ($this->pageUrl !== null && method_exists($event, 'setUrl')) {
            $event->setUrl($this->pageUrl);
        }

        $this->applyConsent($event);

        // Sync client data and send
        $this->syncClientDataToHttpClient();

        return $this->eventsApi->send($event);
    }

    /**
     * Track view item list.
     *
     * @param array<string, mixed> $params
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function viewItemList(array $params = []): Response
    {
        $event = new ViewItemListEvent();

        if (isset($params['item_list_id'])) {
            $event->setItemListId($params['item_list_id']);
            unset($params['item_list_id']);
        }

        if (isset($params['item_list_name'])) {
            $event->setItemListName($params['item_list_name']);
            unset($params['item_list_name']);
        }

        if (isset($params['items'])) {
            $event->setItems($params['items']);
            unset($params['items']);
        }

        if (!empty($params)) {
            $event->setParams($params);
        }

        return $this->track($event);
    }

    /**
     * Track select item.
     *
     * @param Product|array<string, mixed> $item
     * @param array<string, mixed> $params
     * @return Response
     * @throws ValidationException
     * @throws ApiException
     * @throws AuthenticationException
     */
    public function selectItem($item, array $params = []): Response
    {
        if (is_array($item)) {
            $item = Product::fromArray($item);
        }

        $event = new SelectItemEvent($item);

        if (isset($params['item_list_id'])) {
            $event->setItemListId($params['item_list_id']);
            unset($params['item_list_id']);
        }

        if (isset($params['item_list_name'])) {
            $event->setItemListName($params['item_list_name']);
            unset($params['item_list_name']);
        }

        if (!empty($params)) {
            $event->setParams($params);
        }

        return $this->track($event);
    }

    /**
     * Get the Events API.
     *
     * @return EventsApi
     */
    public function events(): EventsApi
    {
        return $this->eventsApi;
    }

    /**
     * Get the configuration.
     *
     * @return Config
     */
    public function getConfig(): Config
    {
        return $this->config;
    }

    /**
     * Take the retry identity of a lead event out of the helper params.
     *
     * @param array<string, mixed> $params
     * @return string|null
     */
    private static function pullEventSalt(array &$params): ?string
    {
        if (!isset($params['eventSalt']) || !is_scalar($params['eventSalt']) || (string) $params['eventSalt'] === '') {
            return null;
        }

        $eventSalt = (string) $params['eventSalt'];
        unset($params['eventSalt']);

        return $eventSalt;
    }

    /**
     * Take the product lines of a lead event out of the helper params.
     *
     * @param array<string, mixed> $params
     * @return array<int, array<string, mixed>|\AxiTrace\Model\Product>|null
     * @throws ValidationException If "products" is present but not a list.
     */
    private static function pullLeadProducts(array &$params): ?array
    {
        if (!array_key_exists('products', $params)) {
            return null;
        }

        $products = $params['products'];
        if (!is_array($products)) {
            throw new ValidationException(
                sprintf(
                    'Invalid products: expected a list of products, got %s. Example: "products" => '
                    . '[["sku" => "SKU-001", "name" => "Product 1", "finalUnitPrice" => 89.99, "quantity" => 1]].',
                    is_object($products) ? get_class($products) : gettype($products)
                ),
                400
            );
        }
        unset($params['products']);

        return array_values($products);
    }

    /**
     * Take the inquiry message of a lead event out of the helper params, when it is a string.
     * Any other type stays in params, as before the message existed.
     *
     * @param array<string, mixed> $params
     * @return string|null
     */
    private static function pullLeadMessage(array &$params): ?string
    {
        if (!isset($params['message']) || !is_string($params['message'])) {
            return null;
        }

        $message = $params['message'];
        unset($params['message']);

        return $message;
    }

    /**
     * Take the value and currency of a lead event out of the helper params, when both are set.
     *
     * @param array<string, mixed> $params
     * @return array{0: float, 1: string}|null
     */
    private static function pullLeadValue(array &$params): ?array
    {
        if (
            !isset($params['value'], $params['currency'])
            || !is_numeric($params['value'])
            || !is_string($params['currency'])
            || $params['currency'] === ''
        ) {
            return null;
        }

        $value = [(float) $params['value'], $params['currency']];
        unset($params['value'], $params['currency']);

        return $value;
    }

    /**
     * The user ID set with setUserId() (or withContext()) on an event that
     * keeps the visitor ID in its client block (form.submit, transaction), so
     * it is not lost: those events bypass track() and applyIdentifiers().
     *
     * @param EventInterface $event
     */
    private function applyUserId(EventInterface $event): void
    {
        if ($this->userId !== null && method_exists($event, 'getUserId') && $event->getUserId() === null) {
            $event->setUserId($this->userId);
        }
    }

    /**
     * Apply identifiers to an event.
     *
     * @param EventInterface $event
     */
    private function applyIdentifiers(EventInterface $event): void
    {
        // Only apply if event supports these methods (AbstractEvent)
        if (!method_exists($event, 'setClientId')) {
            return;
        }

        // Apply client ID if not already set
        if ($this->clientId !== null && $event->getClientId() === null) {
            $event->setClientId($this->clientId);
        } elseif ($this->autoReadCookies && $event->getClientId() === null) {
            $cookieClientId = CookieHelper::getVisitorId();
            if ($cookieClientId !== null) {
                $event->setClientId($cookieClientId);
            }
        }

        // Apply user ID if not already set
        if ($this->userId !== null && $event->getUserId() === null) {
            $event->setUserId($this->userId);
        }

        // Apply session ID if not already set
        if ($this->sessionId !== null && $event->getSessionId() === null) {
            $event->setSessionId($this->sessionId);
        } elseif ($this->autoReadCookies && $event->getSessionId() === null) {
            $cookieSessionId = CookieHelper::getSessionId();
            if ($cookieSessionId !== null) {
                $event->setSessionId($cookieSessionId);
            }
        }

        // Apply Facebook cookies if auto-read is enabled
        if ($this->autoReadCookies) {
            $fbp = CookieHelper::getFbp();
            if ($fbp !== null) {
                $event->setFbp($fbp);
            }

            $fbc = CookieHelper::getFbc();
            if ($fbc !== null) {
                $event->setFbc($fbc);
            }

            // Apply auto-detected attribution params (fbclid, utm_source, etc.)
            // CRITICAL: This ensures server-side attribution when JS SDK PageView fails
            // NOTE: This is inside autoReadCookies block for Facebook cookies,
            // but attribution URL params are applied below regardless
        }

        // Always apply auto-detected attribution params from URL ($_GET)
        // These are NOT cookies and should be applied regardless of autoReadCookies flag
        // This includes: fbclid, utm_source, utm_medium, gclid, ttclid, etc.
        if (!empty($this->attributionParams) && method_exists($event, 'setParams')) {
            // Get existing params and merge with attribution
            // Attribution params have lower priority - existing params override
            $existingParams = method_exists($event, 'getParams') ? $event->getParams() : [];
            $mergedParams = array_merge($this->attributionParams, $existingParams);
            $event->setParams($mergedParams);
        }

        $this->applyConsent($event);
    }

    /**
     * Stamp the consent state supplied through withContext() onto an event.
     *
     * It rides in params.consent, the single key every AxiTrace surface reads: the
     * ingestion API keeps it on the queued event and the event worker decides from it
     * whether the conversion may be forwarded to an ad platform. The context value is
     * authoritative, so it is applied last and overwrites anything a caller put in the
     * event params.
     *
     * @param EventInterface $event
     * @return void
     */
    private function applyConsent(EventInterface $event): void
    {
        if ($this->consent === null || !method_exists($event, 'addParam')) {
            return;
        }

        $event->addParam('consent', $this->consent);
    }
}
