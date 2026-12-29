<?php

declare(strict_types=1);

namespace Selfoss\helpers;

use Exception;
use Fossar\GuzzleTranscoder\GuzzleTranscoder;
use GuzzleHttp;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use Monolog\Logger;
use Override;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Selfoss\helpers\Configuration\LoggerLevel;

/**
 * Helper class for web request
 *
 * @copyright  Copyright (c) Tobias Zeising (http://www.aditu.de)
 * @license    GPLv3 (https://www.gnu.org/licenses/gpl-3.0.html)
 * @author     Alexandre Rossi <alexandre.rossi@gmail.com>
 */
class WebClient implements ClientInterface {
    private ?GuzzleHttp\Client $httpClient = null;

    public function __construct(
        private readonly Configuration $configuration,
        private readonly HttpFactory $httpFactory,
        private readonly Logger $logger
    ) {
    }

    /**
     * Provide a HTTP client for use by spouts
     */
    public function getHttpClient(): GuzzleHttp\Client {
        if ($this->httpClient === null) {
            $httpClient = new GuzzleHttp\Client($this->createHttpClientConfig());

            $this->httpClient = $httpClient;
        }

        return $this->httpClient;
    }

    /**
     * Create a config for HTTP client for use by spouts.
     *
     * @return array<string, mixed> $config
     */
    public function createHttpClientConfig(): array {
        $stack = HandlerStack::create();
        $stack->push(new GuzzleTranscoder());

        if ($this->configuration->loggerLevel === LoggerLevel::Debug) {
            if ($this->configuration->debug === 0) {
                $logFormat = GuzzleHttp\MessageFormatter::SHORT;
            } elseif ($this->configuration->debug === 1) {
                $logFormat = ">>>>>>>>\n{req_headers}\n<<<<<<<<\n{res_headers}\n--------\n{error}";
            } else {
                $logFormat = GuzzleHttp\MessageFormatter::DEBUG;
            }

            $logger = GuzzleHttp\Middleware::log(
                $this->logger,
                new GuzzleHttp\MessageFormatter($logFormat),
                \Psr\Log\LogLevel::DEBUG
            );
            $stack->push($logger);
        }

        $ssrfGuard = new SsrfGuard($this->configuration->allowPrivateHosts);
        $stack->push($ssrfGuard, 'ssrf_guard');

        return [
            'allow_redirects' => [
                'track_redirects' => true,
                // Validate every redirect target, not only the initial URL.
                'on_redirect' => $ssrfGuard->onRedirect(),
            ],
            'headers' => [
                'User-Agent' => self::getUserAgent(),
            ],
            'handler' => $stack,
            'timeout' => 60, // seconds
            'curl' => [
                // Guzzle will not send Accept-Encoding by default.
                // https://github.com/guzzle/guzzle/pull/3215
                // Delegate choosing compression method to curl.
                \CURLOPT_ACCEPT_ENCODING => '',
                // Guzzle defaults to \CURL_HTTP_VERSION_1_1,
                // which breaks servers that require HTTP 2.
                // Delegate choosing protocol to curl.
                \CURLOPT_HTTP_VERSION => \CURL_HTTP_VERSION_NONE,
                // Restrict curl to HTTP(S) so a redirect cannot smuggle in
                // file://, gopher:// or similar SSRF-prone schemes.
                \CURLOPT_PROTOCOLS => \CURLPROTO_HTTP | \CURLPROTO_HTTPS,
                \CURLOPT_REDIR_PROTOCOLS => \CURLPROTO_HTTP | \CURLPROTO_HTTPS,
            ],
            'version' => '2',
        ];
    }

    /**
     * get the user agent to use for web based spouts
     *
     * @param ?string[] $agentInfo
     *
     * @return string the user agent string for this spout
     */
    public function getUserAgent(?array $agentInfo = null): string {
        $userAgent = 'Selfoss/' . SELFOSS_VERSION;

        $agentInfo ??= [];

        $agentInfo[] = '+https://selfoss.aditu.de';

        return $userAgent . ' (' . implode('; ', $agentInfo) . ')';
    }

    /**
     * Retrieve content from url
     *
     * @param ?string $agentInfo Extra user agent info to use in the request
     *
     * @throws GuzzleHttp\Exception\GuzzleException When an error is encountered
     * @throws Exception Unless 200 0K response is received
     */
    public function request(string $url, ?string $agentInfo = null): string {
        $response = $this->sendRequest($this->httpFactory->createRequest('GET', $url));
        $data = (string) $response->getBody();

        if ($response->getStatusCode() !== 200) {
            throw new Exception(substr($data, 0, 512));
        }

        return $data;
    }

    #[Override]
    public function sendRequest(RequestInterface $request): ResponseInterface {
        $http = $this->getHttpClient();

        return $http->send($request);
    }

    /**
     * Get effective URL of the response.
     * RedirectMiddleware will need to be enabled for this to work.
     *
     * @param string $url requested URL, to use as a fallback
     * @param ResponseInterface $response response to inspect
     *
     * @return string last URL we were redirected to
     */
    public static function getEffectiveUrl(string $url, ResponseInterface $response): string {
        // Sequence of fetched URLs
        $urlStack = array_merge([$url], $response->getHeader(GuzzleHttp\RedirectMiddleware::HISTORY_HEADER));

        return $urlStack[count($urlStack) - 1];
    }
}
