<?php

use Civi\Api4\Contact;
use Civi\Api4\Membership;

/**
 * Dialoger lookup and creation from the fundraiser code of a donation.
 *
 * @group headless
 */
class CRM_Donutapp_Processor_Greenpeace_DialogerTest extends CRM_Donutapp_Test_DonutappTestCase {

  public function setUp(): void {
    parent::setUp();
    $this->createMembershipType('Förderer');
  }

  /**
   * @dataProvider existingDialogerProvider
   */
  public function testExistingDialoger(string $fundraiserCode, string $dialogerId): void {
    $expected = $dialogerId === '1337' ? $this->dialogerId : $this->createDialoger($dialogerId, 'Arya', 'Stark');

    $this->assertSame($expected, $this->importDonation($fundraiserCode));
    $this->assertSame(1, $this->countDialogers($dialogerId), 'No dialoger was created');
  }

  public static function existingDialogerProvider(): array {
    return [
      'in-house' => ['gpat-1337', '1337'],
      'in-house, sf prefix' => ['gpat-sf1337', '1337'],
      'agency' => ['dda-1234', 'dda-1234'],
      'agency, sf prefix' => ['dda-sf1234', 'dda-1234'],
    ];
  }

  /**
   * A dialoger whose ID changed is still found by the old ID.
   */
  public function testChangedDialogerIdIsFoundByIdentity(): void {
    Contact::update(FALSE)
      ->addValue('dialoger_data.dialoger_id', '9999')
      ->addWhere('id', '=', $this->dialogerId)
      ->execute();

    $this->assertSame($this->dialogerId, $this->importDonation('gpat-1337'));
    $this->assertSame(0, $this->countDialogers('1337'), 'No dialoger was created');
  }

  public function testNewDialogerIsCreated(): void {
    $dialogerId = $this->importDonation('dda-4711', 'Lannister, Tyrion');

    $dialoger = Contact::get(FALSE)
      ->addSelect('contact_type', 'contact_sub_type', 'first_name', 'last_name', 'source',
        'dialoger_data.dialoger_id', 'dialoger_data.dialoger_start_date')
      ->addWhere('id', '=', $dialogerId)
      ->execute()
      ->single();
    $this->assertSame([
      'id' => $dialogerId,
      'contact_type' => 'Individual',
      'contact_sub_type' => ['Dialoger'],
      'first_name' => 'Tyrion',
      'last_name' => 'Lannister',
      'source' => 'Direct Dialog',
      'dialoger_data.dialoger_id' => 'dda-4711',
      'dialoger_data.dialoger_start_date' => date('Y-m-01'),
    ], $dialoger);

    // the next donation finds the new dialoger
    $this->assertSame($dialogerId, $this->importDonation('dda-4711', 'Lannister, Tyrion', 'second@example.org'));
  }

  public function testNewDialogerWithoutFirstName(): void {
    $dialogerId = $this->importDonation('gpat-4711', 'Hodor');

    $dialoger = Contact::get(FALSE)
      ->addSelect('first_name', 'last_name', 'dialoger_data.dialoger_id')
      ->addWhere('id', '=', $dialogerId)
      ->execute()
      ->single();
    $this->assertNull($dialoger['first_name']);
    $this->assertSame('Hodor', $dialoger['last_name']);
    $this->assertSame('4711', $dialoger['dialoger_data.dialoger_id']);
  }

  /**
   * Two contacts with the same dialoger ID: the one who started last wins.
   */
  public function testDuplicateDialogerIdPrefersLatestStartDate(): void {
    $this->createDialoger('2000', 'Old', 'Dialoger', ['dialoger_data.dialoger_start_date' => '2020-01-01']);
    $latest = $this->createDialoger('2000', 'New', 'Dialoger', ['dialoger_data.dialoger_start_date' => '2021-01-01']);
    $this->createDialoger('2000', 'No Date', 'Dialoger');

    $this->assertSame($latest, $this->importDonation('gpat-2000'));
  }

  /**
   * Imports a donation and returns the dialoger of its contract.
   */
  private function importDonation(string $fundraiserCode, string $fundraiserName = 'Stark, Benjen', string $email = 'snow@thewatch.example.org'): int {
    $this->api->records['donations'] = [
      $this->donation([
        'fundraiser_code' => $fundraiserCode,
        'fundraiser_name' => $fundraiserName,
        'donor_email' => $email,
      ]),
    ];
    $this->runImport('DonutDonation');
    $this->assertNoImportErrors();
    return (int) Membership::get(FALSE)
      ->addSelect('membership_general.membership_dialoger')
      ->addWhere('contact_id', '=', $this->findContactByEmail($email)['id'])
      ->execute()
      ->single()['membership_general.membership_dialoger'];
  }

  private function countDialogers(string $dialogerId): int {
    return Contact::get(FALSE)
      ->addWhere('dialoger_data.dialoger_id', '=', $dialogerId)
      ->execute()
      ->count();
  }

}
