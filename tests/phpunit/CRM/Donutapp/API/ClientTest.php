<?php

use GuzzleHttp\Psr7\Response;

/**
 * Formunauts API client: authentication, requests, paging, confirmations and
 * errors.
 *
 * @group headless
 */
class CRM_Donutapp_API_ClientTest extends CRM_Donutapp_Test_DonutappTestCase {

  /**
   * @dataProvider entityProvider
   */
  public function testConfirm(string $apiEntity, string $endpoint): void {
    civicrm_api3($apiEntity, 'confirm', [
      'uid' => 4711,
      'client_id' => self::CLIENT_ID,
      'client_secret' => self::CLIENT_SECRET,
    ]);

    $this->assertCount(2, $this->api->requests);
    [$tokenRequest, $confirmRequest] = $this->api->requests;
    $this->assertSame('POST', $tokenRequest->getMethod());
    $this->assertSame(CRM_Donutapp_Test_FakeFormunautsApi::TOKEN_URL, (string) $tokenRequest->getUri());
    $this->assertSame('Basic ' . base64_encode('client-id:client-secret'), $tokenRequest->getHeaderLine('Authorization'));
    $this->assertSame('application/x-www-form-urlencoded', $tokenRequest->getHeaderLine('Content-Type'));
    $this->assertSame('grant_type=client_credentials', (string) $tokenRequest->getBody());
    // the extension's User-Agent is only sent with API requests
    $this->assertStringStartsWith('GuzzleHttp/', $tokenRequest->getHeaderLine('User-Agent'));

    $this->assertSame('POST', $confirmRequest->getMethod());
    $this->assertSame(CRM_Donutapp_Test_FakeFormunautsApi::API_BASE . $endpoint . '/confirm_retrieval/', (string) $confirmRequest->getUri());
    $this->assertSame('Bearer ' . CRM_Donutapp_Test_FakeFormunautsApi::ACCESS_TOKEN, $confirmRequest->getHeaderLine('Authorization'));
    $this->assertSame('application/json', $confirmRequest->getHeaderLine('Accept'));
    $this->assertSame('application/json', $confirmRequest->getHeaderLine('Content-Type'));
    $version = CRM_Extension_System::singleton()->getMapper()->keyToInfo('at.greenpeace.donutapp')->version;
    $this->assertSame('at.greenpeace.donutapp/' . $version, $confirmRequest->getHeaderLine('User-Agent'));
    $this->assertSame([['uid' => 4711, 'status' => 'success', 'message' => '']], json_decode((string) $confirmRequest->getBody(), TRUE));
  }

  public static function entityProvider(): array {
    return [
      'donation' => ['DonutDonation', 'donations'],
      'petition' => ['DonutPetition', 'petitions'],
    ];
  }

  /**
   * @dataProvider confirmationErrorProvider
   */
  public function testConfirmationErrorFails(string $apiEntity, string $error, string $message): void {
    if ($error === 'uid') {
      $this->api->confirmationUid[4711] = 4712;
    }
    else {
      $this->api->confirmationStatus[4711] = 'error';
    }

    $this->expectException(CRM_Core_Exception::class);
    $this->expectExceptionMessage($message);
    civicrm_api3($apiEntity, 'confirm', [
      'uid' => 4711,
      'client_id' => self::CLIENT_ID,
      'client_secret' => self::CLIENT_SECRET,
    ]);
  }

  public static function confirmationErrorProvider(): array {
    $cases = [];
    foreach (['DonutDonation' => 'donation', 'DonutPetition' => 'petition'] as $apiEntity => $type) {
      $cases["$type: other uid"] = [$apiEntity, 'uid', "Error confirming $type retrieval: UID \"4712\" does not match \"4711"];
      $cases["$type: error status"] = [$apiEntity, 'status', "Error confirming $type retrieval: got status \"error\" after confirmation"];
    }
    return $cases;
  }

  /**
   * @dataProvider limitProvider
   */
  public function testLimitParameter(int $limit, string $query, int $processed): void {
    $petitions = [];
    for ($i = 0; $i < 3; $i++) {
      // petitions without phone and email are discarded and confirmed
      $petitions[] = $this->petition(['donor_email' => '', 'donor_mobile' => '']);
    }
    $this->api->records['petitions'] = $petitions;

    $this->runImport('DonutPetition', ['limit' => $limit]);

    $this->assertSame([$query], array_map(function ($request) {
      return $request->getUri()->getQuery();
    }, $this->api->requestsTo('GET', CRM_Donutapp_Test_FakeFormunautsApi::API_BASE . 'petitions/')));
    $this->assertSame(array_slice(array_column($petitions, 'uid'), 0, $processed), $this->api->confirmedUids('petitions'));
  }

  public static function limitProvider(): array {
    return [
      'limit' => [2, 'page_size=2', 2],
      'negative limit' => [-2, 'page_size=2', 2],
      'no limit' => [0, 'page_size=100', 3],
    ];
  }

  /**
   * One access token per run, for all requests.
   */
  public function testAccessTokenIsReused(): void {
    $this->api->records['petitions'] = [$this->petition(['on_hold' => TRUE])];

    $this->runImport('DonutPetition');
    civicrm_api3('DonutPetition', 'confirm', [
      'uid' => 4711,
      'client_id' => self::CLIENT_ID,
      'client_secret' => self::CLIENT_SECRET,
    ]);

    $this->assertCount(1, $this->api->requestsTo('POST', CRM_Donutapp_Test_FakeFormunautsApi::TOKEN_URL));
    $this->assertCount(3, $this->api->requests);
  }

  /**
   * @dataProvider pagingProvider
   */
  public function testPaging(string $class, string $endpoint, int $records, ?int $limit, array $expectedQueries, int $expectedCount): void {
    $this->api->records[$endpoint] = [];
    for ($i = 1; $i <= $records; $i++) {
      $this->api->records[$endpoint][] = ['uid' => $i];
    }
    CRM_Donutapp_API_Client::setClientId(self::CLIENT_ID);
    CRM_Donutapp_API_Client::setClientSecret(self::CLIENT_SECRET);

    $result = $class::all($limit === NULL ? [] : ['limit' => $limit]);

    $this->assertCount($expectedCount, $result);
    $this->assertContainsOnlyInstancesOf($class, $result);
    $this->assertSame($expectedCount ? range(1, $expectedCount) : [], array_map(function ($entity) {
      return $entity->uid;
    }, $result));
    $queries = array_map(function ($request) {
      return $request->getUri()->getQuery();
    }, $this->api->requestsTo('GET', CRM_Donutapp_Test_FakeFormunautsApi::API_BASE . $endpoint . '/'));
    $this->assertSame($expectedQueries, $queries);
  }

  public static function pagingProvider(): array {
    $cases = [];
    foreach ([CRM_Donutapp_API_Donation::class => 'donations', CRM_Donutapp_API_Petition::class => 'petitions'] as $class => $endpoint) {
      $cases += [
        "$endpoint: no limit, one page" => [$class, $endpoint, 3, NULL, ['page_size=100'], 3],
        "$endpoint: no limit, two pages" => [$class, $endpoint, 150, NULL, ['page_size=100', 'page=2&page_size=100'], 150],
        "$endpoint: limit 0" => [$class, $endpoint, 150, 0, ['page_size=100', 'page=2&page_size=100'], 150],
        "$endpoint: limit below page size" => [$class, $endpoint, 150, 30, ['page_size=30'], 30],
        "$endpoint: limit above page size" => [$class, $endpoint, 250, 120, ['page_size=100', 'page=2&page_size=100'], 120],
        "$endpoint: nothing to retrieve" => [$class, $endpoint, 0, NULL, ['page_size=100'], 0],
      ];
    }
    return $cases;
  }

  /**
   * @dataProvider errorProvider
   */
  public function testErrorResponse(string $request, int $status, string $exceptionClass): void {
    $url = [
      'token' => 'POST ' . CRM_Donutapp_Test_FakeFormunautsApi::TOKEN_URL,
      'list' => 'GET ' . CRM_Donutapp_Test_FakeFormunautsApi::API_BASE . 'donations/',
    ][$request];
    $this->api->overrides[$url] = new Response($status, [], '{"error": "something"}');
    CRM_Donutapp_API_Client::setClientId(self::CLIENT_ID);
    CRM_Donutapp_API_Client::setClientSecret(self::CLIENT_SECRET);

    $this->expectException($exceptionClass);
    $this->expectExceptionMessage((string) $status);
    CRM_Donutapp_API_Donation::all();
  }

  public static function errorProvider(): array {
    return [
      'token 401' => ['token', 401, CRM_Donutapp_API_Error_Authentication::class],
      'token 500' => ['token', 500, CRM_Donutapp_API_Error_BadResponse::class],
      'list 403' => ['list', 403, CRM_Donutapp_API_Error_Authentication::class],
      'list 404' => ['list', 404, CRM_Donutapp_API_Error_Authentication::class],
      'list 502' => ['list', 502, CRM_Donutapp_API_Error_BadResponse::class],
    ];
  }

  /**
   * A failing list request fails the API call; nothing is recorded as import
   * error.
   */
  public function testListErrorFailsImport(): void {
    $this->api->overrides['GET ' . CRM_Donutapp_Test_FakeFormunautsApi::API_BASE . 'donations/'] = new Response(500, [], 'Server Error');

    try {
      $this->runImport('DonutDonation');
      $this->fail('Expected the import to fail');
    }
    catch (CRM_Core_Exception $e) {
      $message = $e->getMessage();
    }

    $this->assertStringContainsString('500 Internal Server Error', $message);
    $this->assertSame([], $this->getImportErrors());
  }

  /**
   * A failing PDF download is an import error of that donation only.
   */
  public function testPdfErrorCreatesImportError(): void {
    $this->createMembershipType('Förderer');
    $failing = $this->donation();
    $valid = $this->donation(['donor_email' => 'next@example.org']);
    $this->api->records['donations'] = [$failing, $valid];
    $this->api->overrides['GET ' . $failing['pdf']] = new Response(502);

    $this->runImport('DonutDonation');

    $messages = $this->getImportErrorMessages();
    $this->assertCount(1, $messages);
    $this->assertStringContainsString('502 Bad Gateway', $messages[0]);
    $this->assertSame([$valid['uid']], $this->api->confirmedUids('donations'));
  }

  /**
   * @dataProvider entityProvider
   */
  public function testUnknownProcessor(string $apiEntity): void {
    $entity = $apiEntity === 'DonutDonation' ? 'Donation' : 'Petition';
    $this->expectException(CRM_Core_Exception::class);
    $this->expectExceptionMessage("Processor 'Other' incomplete, class CRM_Donutapp_Processor_Other_$entity not found.");
    $this->runImport($apiEntity, ['processor' => 'Other']);
  }

}
