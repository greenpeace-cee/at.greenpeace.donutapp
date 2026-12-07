<?php

use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Fake Formunauts API, installed as the Guzzle handler of the API client.
 *
 * Routes requests by method and URL, serves the configured records with
 * Formunauts-style pagination and records every request it receives.
 */
class CRM_Donutapp_Test_FakeFormunautsApi {

  public const API_BASE = 'https://app.formunauts.com/api/v2/';
  public const TOKEN_URL = 'https://app.formunauts.com/o/token/';
  public const ACCESS_TOKEN = '9QYEBKqnu8sJruCFyZtjeTJmXiLTEa';

  /**
   * Records served by the list endpoints, keyed by endpoint ("donations",
   * "petitions", "teams", "workshifts").
   *
   * @var array
   */
  public $records = [
    'donations' => [],
    'petitions' => [],
    'teams' => [],
    'workshifts' => [],
  ];

  /**
   * Fundraisers by ID.
   *
   * @var array
   */
  public $fundraisers = [];

  /**
   * PDF contents by URL. Unknown PDF URLs get a generated content.
   *
   * @var array
   */
  public $pdfs = [];

  /**
   * Responses that replace the default for a "METHOD url" key, e.g. to simulate
   * errors. The url is matched with its query string first, then without.
   *
   * @var \Psr\Http\Message\ResponseInterface[]
   */
  public $overrides = [];

  /**
   * Status returned for confirmations, by uid. Default: "success".
   *
   * @var array
   */
  public $confirmationStatus = [];

  /**
   * UID returned for confirmations, by requested uid. Default: the requested uid.
   *
   * @var array
   */
  public $confirmationUid = [];

  /**
   * @var \Psr\Http\Message\RequestInterface[]
   */
  public $requests = [];

  /**
   * Install the fake as handler of both API clients.
   */
  public function install(): void {
    $stack = HandlerStack::create(function (RequestInterface $request, array $options) {
      return Create::promiseFor($this->handle($request));
    });
    CRM_Donutapp_API_Client::setupClient(['handler' => $stack]);
    CRM_Donutapp_API_Client::setupOauth2Client(['handler' => $stack]);
  }

  public static function pdfFor(string $url): string {
    return '%PDF-1.4 fake ' . md5($url);
  }

  /**
   * Requests whose method and URL (without query string) match.
   *
   * @return \Psr\Http\Message\RequestInterface[]
   */
  public function requestsTo(string $method, string $url): array {
    return array_values(array_filter($this->requests, function (RequestInterface $request) use ($method, $url) {
      return $request->getMethod() === $method && self::urlWithoutQuery($request) === $url;
    }));
  }

  /**
   * UIDs confirmed through POST <endpoint>/confirm_retrieval.
   */
  public function confirmedUids(string $endpoint): array {
    $uids = [];
    foreach ($this->requestsTo('POST', self::API_BASE . $endpoint . '/confirm_retrieval/') as $request) {
      foreach (json_decode((string) $request->getBody(), TRUE) as $confirmation) {
        $uids[] = $confirmation['uid'];
      }
    }
    return $uids;
  }

  private static function urlWithoutQuery(RequestInterface $request): string {
    return (string) $request->getUri()->withQuery('');
  }

  private function handle(RequestInterface $request): Response {
    $this->requests[] = $request;
    $url = self::urlWithoutQuery($request);
    $key = $request->getMethod() . ' ' . $url;
    $fullKey = $request->getMethod() . ' ' . $request->getUri();
    if (isset($this->overrides[$fullKey]) || isset($this->overrides[$key])) {
      return $this->overrides[$fullKey] ?? $this->overrides[$key];
    }
    if ($request->getMethod() === 'POST' && $url === self::TOKEN_URL) {
      return $this->json([
        'access_token' => self::ACCESS_TOKEN,
        'token_type' => 'Bearer',
        'expires_in' => 172800,
        'scope' => 'read write',
      ]);
    }
    if (strpos($url, self::API_BASE) !== 0) {
      return new Response(404, [], 'Unknown host or path: ' . $url);
    }
    $path = substr($url, strlen(self::API_BASE));
    parse_str($request->getUri()->getQuery(), $query);

    if ($request->getMethod() === 'GET' && preg_match('#^(donations|petitions)/pdf/$#', $path)) {
      $fullUrl = (string) $request->getUri();
      return new Response(200, ['Content-Type' => 'application/pdf'], $this->pdfs[$fullUrl] ?? self::pdfFor($fullUrl));
    }
    if ($request->getMethod() === 'POST' && preg_match('#^(donations|petitions)/confirm_retrieval/$#', $path)) {
      $result = [];
      foreach (json_decode((string) $request->getBody(), TRUE) as $confirmation) {
        $uid = $confirmation['uid'];
        $result[] = [
          'status' => $this->confirmationStatus[$uid] ?? 'success',
          'message' => '',
          'uid' => $this->confirmationUid[$uid] ?? $uid,
          'confirmation_date' => '2019-10-30T11:25:12.335209Z',
        ];
      }
      return $this->json($result);
    }
    if ($request->getMethod() === 'GET' && preg_match('#^fundraisers/(\d+)$#', $path, $match)) {
      if (!isset($this->fundraisers[$match[1]])) {
        return new Response(404, [], '{"detail":"Not found."}');
      }
      return $this->json($this->fundraisers[$match[1]]);
    }
    if ($request->getMethod() === 'GET' && preg_match('#^(donations|petitions|teams|workshifts)/$#', $path, $match)) {
      return $this->json($this->page($match[1], $query));
    }
    return new Response(404, [], 'Unknown endpoint: ' . $key);
  }

  private function page(string $endpoint, array $query): array {
    $pageSize = (int) ($query['page_size'] ?? 100);
    $page = (int) ($query['page'] ?? 1);
    $records = $this->records[$endpoint];
    $next = NULL;
    if (count($records) > $page * $pageSize) {
      $next = self::API_BASE . $endpoint . '/?' . http_build_query(['page' => $page + 1, 'page_size' => $pageSize]);
    }
    return [
      'count' => count($records),
      'total_pages' => max(1, (int) ceil(count($records) / $pageSize)),
      'next' => $next,
      'previous' => NULL,
      'results' => array_slice($records, ($page - 1) * $pageSize, $pageSize),
    ];
  }

  private function json($data): Response {
    return new Response(200, ['Content-Type' => 'application/json'], json_encode($data));
  }

}
