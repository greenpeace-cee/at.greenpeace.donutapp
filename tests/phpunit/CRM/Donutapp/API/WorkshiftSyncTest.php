<?php

use Civi\Api4\Contact;
use Civi\Api4\CustomValue;

/**
 * FormunautsWorkshift.sync: fundraiser work shifts as custom values of
 * dialogers.
 *
 * The sync waits one second per Formunauts request, so the fixtures are small.
 *
 * @group headless
 */
class CRM_Donutapp_API_WorkshiftSyncTest extends CRM_Donutapp_Test_DonutappTestCase {

  public function setUp(): void {
    parent::setUp();
    $this->api->fundraisers = [
      11 => $this->fundraiser(11, '1337', 'Benjen', 'Stark'),
      12 => $this->fundraiser(12, '4711', 'Tyrion', 'Lannister'),
      13 => $this->fundraiser(13, 'sf1337', 'Benjen', 'Stark'),
    ];
    $this->api->records['workshifts'] = [
      ['id' => 5, 'name' => 'Full day', 'weight' => 8.5],
      ['id' => 6, 'name' => 'Half day', 'weight' => 4.25],
      ['id' => 7, 'name' => 'Full day (weekend)', 'weight' => 8.5],
      ['id' => 8, 'name' => 'Long day', 'weight' => 10],
    ];
  }

  public function testSyncCreatesWorkshifts(): void {
    $this->api->records['teams'] = [
      $this->team(158, [
        $this->shift(101, 11, 5, '2026-01-15'),
        $this->shift(102, 12, 6, '2026-01-16'),
        $this->shift(103, 11, 6, '2026-01-17'),
      ]),
    ];

    $result = $this->sync();

    $this->assertSame(['total' => 3, 'created' => 3, 'updated' => 0, 'deleted' => 0], $result['values']);
    $newDialoger = Contact::get(FALSE)
      ->addSelect('contact_sub_type', 'first_name', 'last_name', 'dialoger_data.dialoger_id', 'source',
        'email_primary.email', 'phone_primary.phone', 'address_primary.city')
      ->addWhere('dialoger_data.dialoger_id', '=', '4711')
      ->execute()
      ->single();
    $this->assertSame([
      'contact_sub_type' => ['Dialoger'],
      'first_name' => 'Tyrion',
      'last_name' => 'Lannister',
      'dialoger_data.dialoger_id' => '4711',
      'source' => NULL,
      'email_primary.email' => NULL,
      'phone_primary.phone' => NULL,
      'address_primary.city' => NULL,
    ], array_diff_key($newDialoger, ['id' => 1]));
    $this->assertSame([
      ['entity_id' => $this->dialogerId, 'external_id' => 101, 'workshift_id' => 5, 'date' => '2026-01-15 00:00:00', 'hours' => 8.5],
      ['entity_id' => $newDialoger['id'], 'external_id' => 102, 'workshift_id' => 6, 'date' => '2026-01-16 00:00:00', 'hours' => 4.25],
      ['entity_id' => $this->dialogerId, 'external_id' => 103, 'workshift_id' => 6, 'date' => '2026-01-17 00:00:00', 'hours' => 4.25],
    ], $this->getWorkshiftRows());
    // fundraisers and work shifts are fetched once per run
    $this->assertSame([
      'POST ' . CRM_Donutapp_Test_FakeFormunautsApi::TOKEN_URL,
      'GET ' . CRM_Donutapp_Test_FakeFormunautsApi::API_BASE . 'teams/?page_size=10&page=1',
      'GET ' . CRM_Donutapp_Test_FakeFormunautsApi::API_BASE . 'fundraisers/11',
      'GET ' . CRM_Donutapp_Test_FakeFormunautsApi::API_BASE . 'workshifts/?page_size=20&page=1',
      'GET ' . CRM_Donutapp_Test_FakeFormunautsApi::API_BASE . 'fundraisers/12',
    ], $this->getRequestLines());
  }

  public function testSyncUpdatesAndDeletesWorkshifts(): void {
    $otherDialoger = $this->createDialoger('4711', 'Tyrion', 'Lannister');
    $this->createWorkshift($this->dialogerId, 101, 5, '2026-01-15', 8.5);
    $this->createWorkshift($this->dialogerId, 102, 5, '2026-01-16', 8.5);
    $this->createWorkshift($this->dialogerId, 103, 5, '2026-01-17', 8.5);
    $this->createWorkshift($otherDialoger, 104, 5, '2026-01-18', 8.5);
    $this->createWorkshift($this->dialogerId, 105, 5, '2026-01-19', 8.5);
    $this->createWorkshift($this->dialogerId, 106, 8, '2026-01-21', 10.0);
    $this->api->records['teams'] = [
      $this->team(158, [
        // unchanged
        $this->shift(101, 11, 5, '2026-01-15'),
        // other date and work shift
        $this->shift(102, 11, 6, '2026-01-20'),
        // other fundraiser
        $this->shift(104, 11, 5, '2026-01-18'),
        // other work shift with the same hours
        $this->shift(105, 11, 7, '2026-01-19'),
        // unchanged, whole hours
        $this->shift(106, 11, 8, '2026-01-21'),
      ]),
    ];

    $result = $this->sync();

    $this->assertSame(['total' => 5, 'created' => 0, 'updated' => 3, 'deleted' => 1], $result['values']);
    $this->assertSame([
      ['entity_id' => $this->dialogerId, 'external_id' => 101, 'workshift_id' => 5, 'date' => '2026-01-15 00:00:00', 'hours' => 8.5],
      ['entity_id' => $this->dialogerId, 'external_id' => 102, 'workshift_id' => 6, 'date' => '2026-01-20 00:00:00', 'hours' => 4.25],
      ['entity_id' => $this->dialogerId, 'external_id' => 104, 'workshift_id' => 5, 'date' => '2026-01-18 00:00:00', 'hours' => 8.5],
      ['entity_id' => $this->dialogerId, 'external_id' => 105, 'workshift_id' => 7, 'date' => '2026-01-19 00:00:00', 'hours' => 8.5],
      ['entity_id' => $this->dialogerId, 'external_id' => 106, 'workshift_id' => 8, 'date' => '2026-01-21 00:00:00', 'hours' => 10],
    ], $this->getWorkshiftRows());
  }

  public function testUnknownWorkShiftFailsSync(): void {
    $this->api->records['teams'] = [
      $this->team(158, [$this->shift(101, 11, 99, '2026-01-15')]),
    ];

    $this->expectException(CRM_Core_Exception::class);
    $this->expectExceptionMessage('Unknown work shift 99 in fundraiser work shift 101');
    $this->sync();
  }

  /**
   * The sync doesn't depend on the permissions of the user running it.
   */
  public function testSyncWithoutPermissions(): void {
    $this->createWorkshift($this->dialogerId, 102, 5, '2026-01-14', 8.5);
    $this->createWorkshift($this->dialogerId, 103, 5, '2026-01-16', 8.5);
    $this->api->records['teams'] = [
      $this->team(158, [
        $this->shift(101, 11, 5, '2026-01-15'),
        $this->shift(102, 11, 6, '2026-01-14'),
      ]),
    ];
    CRM_Core_Config::singleton()->userPermissionClass->permissions = ['access CiviCRM'];

    $result = $this->sync();

    $this->assertSame(['total' => 2, 'created' => 1, 'updated' => 1, 'deleted' => 1], $result['values']);
    $this->assertSame([101, 102], array_column($this->getWorkshiftRows(), 'external_id'));
  }

  public function testOffsetDate(): void {
    $this->createWorkshift($this->dialogerId, 101, 5, '2025-12-31', 1.5);
    $this->api->records['teams'] = [
      $this->team(158, [
        $this->shift(101, 11, 5, '2025-12-31'),
        $this->shift(102, 11, 5, '2025-12-30'),
        $this->shift(103, 11, 5, '2026-01-01'),
      ]),
    ];

    $result = $this->sync(['offset_date' => '2026-01-01']);

    $this->assertSame(['total' => 1, 'created' => 1, 'updated' => 0, 'deleted' => 0], $result['values']);
    // shifts before the offset date are neither updated nor deleted
    $this->assertSame([
      ['entity_id' => $this->dialogerId, 'external_id' => 101, 'workshift_id' => 5, 'date' => '2025-12-31 00:00:00', 'hours' => 1.5],
      ['entity_id' => $this->dialogerId, 'external_id' => 103, 'workshift_id' => 5, 'date' => '2026-01-01 00:00:00', 'hours' => 8.5],
    ], $this->getWorkshiftRows());
  }

  /**
   * @dataProvider customerFilterProvider
   */
  public function testCustomerFilter($filter, array $expectedExternalIds): void {
    \Civi::settings()->set('donutapp_workshift_customer_filter', $filter);
    $this->createWorkshift($this->dialogerId, 102, 5, '2026-01-15', 8.5);
    $this->api->records['teams'] = [
      $this->team(158, [$this->shift(101, 11, 5, '2026-01-15')]),
      $this->team(999, [$this->shift(102, 11, 5, '2026-01-15')]),
    ];

    $this->sync();

    $this->assertSame($expectedExternalIds, array_column($this->getWorkshiftRows(), 'external_id'));
  }

  public static function customerFilterProvider(): array {
    return [
      // shifts of other customers are deleted
      'filter (production)' => [['158'], [101]],
      'no filter' => [NULL, [101, 102]],
      'empty filter' => [[], [101, 102]],
    ];
  }

  public function testSfFundraiserIsIgnored(): void {
    $this->api->records['teams'] = [
      $this->team(158, [$this->shift(101, 13, 5, '2026-01-15')]),
    ];

    $result = $this->sync();

    $this->assertSame(['total' => 0, 'created' => 0, 'updated' => 0, 'deleted' => 0], $result['values']);
    $this->assertSame([], $this->getWorkshiftRows());
    $this->assertSame(0, Contact::get(FALSE)->addWhere('dialoger_data.dialoger_id', '=', 'sf1337')->execute()->count());
  }

  public function testNewDialogerWithContactDetails(): void {
    \Civi::settings()->set('donutapp_sync_fundraiser_contact_details', TRUE);
    $this->api->records['teams'] = [
      $this->team(158, [$this->shift(101, 12, 5, '2026-01-15')]),
    ];

    $this->sync();

    $dialoger = Contact::get(FALSE)
      ->addSelect('email_primary.email', 'email_primary.location_type_id:name', 'phone_primary.phone',
        'phone_primary.phone_type_id:name', 'address_primary.street_address', 'address_primary.postal_code',
        'address_primary.city', 'address_primary.location_type_id:name')
      ->addWhere('dialoger_data.dialoger_id', '=', '4711')
      ->execute()
      ->single();
    $this->assertSame([
      'email_primary.email' => 'tyrion@example.org',
      'email_primary.location_type_id:name' => 'Main',
      'phone_primary.phone' => '+43 1 2345678',
      'phone_primary.phone_type_id:name' => 'Phone',
      'address_primary.street_address' => 'Hauptstraße 1',
      'address_primary.postal_code' => '1010',
      'address_primary.city' => 'Wien',
      'address_primary.location_type_id:name' => 'Home',
    ], array_diff_key($dialoger, ['id' => 1]));
  }

  public function testPaging(): void {
    $teams = [];
    for ($i = 1; $i <= 10; $i++) {
      $teams[] = $this->team(999, []);
    }
    $teams[] = $this->team(158, [$this->shift(101, 11, 26, '2026-01-15')]);
    $this->api->records['teams'] = $teams;
    for ($i = 7; $i <= 26; $i++) {
      $this->api->records['workshifts'][] = ['id' => $i, 'name' => "Shift $i", 'weight' => $i + 0.5];
    }

    $this->sync();

    $this->assertSame([26.5], array_column($this->getWorkshiftRows(), 'hours'));
    $requests = $this->getRequestLines();
    $this->assertContains('GET ' . CRM_Donutapp_Test_FakeFormunautsApi::API_BASE . 'teams/?page_size=10&page=2', $requests);
    $this->assertContains('GET ' . CRM_Donutapp_Test_FakeFormunautsApi::API_BASE . 'workshifts/?page_size=20&page=2', $requests);
  }

  private function sync(array $params = []): array {
    return civicrm_api3('FormunautsWorkshift', 'sync', $params + [
      'client_id' => self::CLIENT_ID,
      'client_secret' => self::CLIENT_SECRET,
    ]);
  }

  private function fundraiser(int $id, string $code, string $firstName, string $lastName): array {
    return [
      'id' => $id,
      'fundraiser_code' => $code,
      'first_name' => $firstName,
      'last_name' => $lastName,
      'email' => strtolower($firstName) . '@example.org',
      'phone_number' => '+43 1 2345678',
      'street' => 'Hauptstraße 1',
      'zip_code' => '1010',
      'city' => 'Wien',
    ];
  }

  private function team(int $customer, array $shifts): array {
    static $id = 1;
    return [
      'id' => $id++,
      'customer' => $customer,
      'team_fundraiser_work_shifts' => $shifts,
    ];
  }

  private function shift(int $id, int $fundraiser, int $workShift, string $date): array {
    return [
      'id' => $id,
      'fundraiser' => $fundraiser,
      'work_shift' => $workShift,
      'date' => $date,
    ];
  }

  private function createWorkshift(int $contactId, int $externalId, int $workshiftId, string $date, float $hours): void {
    CustomValue::create('fundraiser_workshift', FALSE)
      ->addValue('entity_id', $contactId)
      ->addValue('external_id', $externalId)
      ->addValue('workshift_id', $workshiftId)
      ->addValue('date', $date)
      ->addValue('hours', $hours)
      ->execute();
  }

  /**
   * All rows of the work shift table, as SQL consumers see them.
   */
  private function getWorkshiftRows(): array {
    $rows = CRM_Core_DAO::executeQuery("SELECT JSON_OBJECT('entity_id', entity_id, 'external_id', external_id,
      'workshift_id', workshift_id, 'date', `date`, 'hours', hours) AS json
      FROM civicrm_value_fundraiser_workshift ORDER BY external_id")->fetchAll();
    return array_map(function ($row) {
      return json_decode($row['json'], TRUE);
    }, $rows);
  }

  private function getRequestLines(): array {
    return array_map(function ($request) {
      return $request->getMethod() . ' ' . $request->getUri();
    }, $this->api->requests);
  }

}
