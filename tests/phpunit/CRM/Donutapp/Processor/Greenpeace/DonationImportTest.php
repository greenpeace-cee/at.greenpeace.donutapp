<?php

use Civi\Api4\Activity;
use Civi\Api4\Contact;
use Civi\Api4\Contribution;
use Civi\Api4\ContributionRecur;
use Civi\Api4\File;
use Civi\Api4\Group;
use Civi\Api4\GroupContact;
use Civi\Api4\Membership;
use Civi\Api4\SubscriptionHistory;

/**
 * DonutDonation.import: contracts, one-off donations and their side effects.
 *
 * @group headless
 */
class CRM_Donutapp_Processor_Greenpeace_DonationImportTest extends CRM_Donutapp_Test_DonutappTestCase {

  /**
   * @var int
   */
  private $membershipTypeId;

  /**
   * @var string
   */
  private $timezone;

  public function setUp(): void {
    parent::setUp();
    $this->timezone = date_default_timezone_get();
    date_default_timezone_set('Europe/Vienna');
    $this->membershipTypeId = $this->createMembershipType('Förderer');
  }

  public function tearDown(): void {
    date_default_timezone_set($this->timezone);
    parent::tearDown();
  }

  public function testRecurringDonationCreatesContract(): void {
    $donation = $this->donation(['uid' => 12345]);
    $this->api->records['donations'] = [$donation];

    $this->runImport('DonutDonation');

    $this->assertNoImportErrors();
    $contactId = $this->findContactByEmail('snow@thewatch.example.org')['id'];
    $membership = $this->getMembership($contactId);
    $this->assertEquals($this->membershipTypeId, $membership['membership_type_id']);
    // createtime 2019-10-29T16:30:24Z in the site's timezone
    $this->assertSame('2019-10-29', $membership['join_date']);
    $this->assertSame(date('Y-m-d'), $membership['start_date']);
    $this->assertEquals($this->defaultCampaignId, $membership['campaign_id']);
    $this->assertSame('F2F', $membership['membership_general.membership_channel']);
    $this->assertSame('GT12345', $membership['membership_general.membership_contract']);
    $this->assertEquals($this->dialogerId, $membership['membership_general.membership_dialoger']);
    $this->assertSame(180.0, (float) $membership['membership_payment.membership_annual']);
    $this->assertSame('AT611904300234573201', CRM_Contract_BankingLogic::getIBANforBankAccount($membership['membership_payment.from_ba']));
    $this->assertEquals($contactId, civicrm_api3('BankingAccount', 'getvalue', [
      'id' => $membership['membership_payment.from_ba'],
      'return' => 'contact_id',
    ]));
    $this->assertEquals(CRM_Contract_BankingLogic::getCreditorBankAccount(), $membership['membership_payment.to_ba']);

    $mandate = civicrm_api3('SepaMandate', 'getsingle', ['contact_id' => $contactId]);
    $this->assertSame('civicrm_contribution_recur', $mandate['entity_table']);
    $this->assertSame('RCUR', $mandate['type']);
    $this->assertSame('FRST', $mandate['status']);
    $this->assertSame('AT611904300234573201', $mandate['iban']);
    $this->assertEquals(\CRM_Sepa_Logic_Settings::getSetting('batching_default_creditor'), $mandate['creditor_id']);
    $recur = ContributionRecur::get(FALSE)
      ->addSelect('amount', 'currency', 'frequency_unit', 'frequency_interval', 'campaign_id', 'financial_type_id:name')
      ->addWhere('id', '=', $mandate['entity_id'])
      ->execute()
      ->single();
    $this->assertSame(15.0, (float) $recur['amount']);
    $this->assertSame('EUR', $recur['currency']);
    $this->assertSame('month', $recur['frequency_unit']);
    $this->assertSame(1, $recur['frequency_interval']);
    $this->assertSame($this->defaultCampaignId, $recur['campaign_id']);
    $this->assertSame('Member Dues', $recur['financial_type_id:name']);
    $this->assertEquals($mandate['entity_id'], $membership['membership_payment.membership_recurring_contribution']);

    $this->assertFileContent($membership['membership_general.contract_file'], CRM_Donutapp_Test_FakeFormunautsApi::pdfFor($donation['pdf']));
    $this->assertCount(1, $this->getActivities('Contract_Signed', $contactId));
    $this->assertSame([12345], $this->api->confirmedUids('donations'));
  }

  /**
   * The contact is matched or created by XCM with the "DD" profile.
   */
  public function testContactDataIsSentToXcm(): void {
    $this->api->records['donations'] = [
      $this->donation([
        'donor_academic_title' => 'Dr.',
        'donor_street' => ' Main Street ',
        'donor_house_number' => ' 1/2 ',
        'donor_mobile' => '+43664123456',
        'donor_phone' => '+4312345678',
      ]),
      $this->donation([
        'donor_email' => 'mobile-missing@example.org',
        'donor_mobile' => '',
        'donor_phone' => '+4312345678',
        'donor_street' => NULL,
        'donor_house_number' => NULL,
        'donor_date_of_birth' => NULL,
        'donor_city' => '',
      ]),
    ];

    $this->runImport('DonutDonation');

    $this->assertNoImportErrors();
    $this->assertSame([
      [
        'xcm_profile' => 'DD',
        'formal_title' => 'Dr.',
        'first_name' => 'Jon',
        'last_name' => 'Snow',
        'gender_id' => 'female',
        'prefix_id' => 2,
        'birth_date' => '1961-11-14',
        'country_id' => 'AT',
        'postal_code' => '1234',
        'city' => 'Castle Black',
        'street_address' => 'Main Street 1/2',
        'email' => 'snow@thewatch.example.org',
        'phone' => '+43664123456',
      ],
      [
        'xcm_profile' => 'DD',
        'first_name' => 'Jon',
        'last_name' => 'Snow',
        'gender_id' => 'female',
        'prefix_id' => 2,
        'country_id' => 'AT',
        'postal_code' => '1234',
        'email' => 'mobile-missing@example.org',
        'phone' => '+4312345678',
      ],
    ], $this->getApiCallParams('Contact', 'getorcreate'));
    $contact = Contact::get(FALSE)
      ->addSelect('first_name', 'last_name', 'formal_title', 'gender_id:name', 'prefix_id:name', 'birth_date',
        'address_primary.street_address', 'address_primary.postal_code', 'address_primary.city',
        'address_primary.country_id:name')
      ->addWhere('email_primary.email', '=', 'snow@thewatch.example.org')
      ->execute()
      ->single();
    $this->assertSame([
      'first_name' => 'Jon',
      'last_name' => 'Snow',
      'formal_title' => 'Dr.',
      'gender_id:name' => 'Female',
      'prefix_id:name' => 'Ms.',
      'birth_date' => '1961-11-14',
      'address_primary.street_address' => 'Main Street 1/2',
      'address_primary.postal_code' => '1234',
      'address_primary.city' => 'Castle Black',
      'address_primary.country_id:name' => 'AT',
    ], array_diff_key($contact, ['id' => 1]));
  }

  /**
   * @dataProvider frequencyProvider
   */
  public function testPaymentFrequency(string $annualAmount, int $interval, float $amount, int $months): void {
    $this->api->records['donations'] = [
      $this->donation(['donation_amount_annual' => $annualAmount, 'direct_debit_interval' => $interval]),
    ];

    $this->runImport('DonutDonation');

    $this->assertNoImportErrors();
    $contactId = $this->findContactByEmail('snow@thewatch.example.org')['id'];
    $mandate = civicrm_api3('SepaMandate', 'getsingle', ['contact_id' => $contactId]);
    $recur = ContributionRecur::get(FALSE)
      ->addWhere('id', '=', $mandate['entity_id'])
      ->execute()
      ->single();
    $this->assertSame($amount, (float) $recur['amount']);
    $this->assertSame('month', $recur['frequency_unit']);
    $this->assertSame($months, $recur['frequency_interval']);
    $this->assertSame((float) str_replace(',', '.', $annualAmount), (float) $this->getMembership($contactId)['membership_payment.membership_annual']);
  }

  public static function frequencyProvider(): array {
    return [
      'quarterly' => ['120', 4, 30.0, 3],
      'half-yearly' => ['99,50', 2, 49.75, 6],
      'yearly' => ['60,00', 1, 60.0, 12],
    ];
  }

  /**
   * @dataProvider invalidDonationProvider
   */
  public function testInvalidDonationCreatesImportError(array $values, string $error): void {
    $donation = $this->donation($values);
    $valid = $this->donation(['donor_email' => 'next@example.org']);
    $this->api->records['donations'] = [$donation, $valid];

    $this->runImport('DonutDonation');

    $this->assertSame([$error], $this->getImportErrorMessages());
    $importError = $this->getImportErrors()[0];
    $this->assertSame('DonutApp Donation Error', $importError['subject']);
    $this->assertSame('Scheduled', $importError['status_id:name']);
    $this->assertStringContainsString('[uid] => ' . $donation['uid'], $importError['details']);
    // only the valid donation is confirmed
    $this->assertSame([$valid['uid']], $this->api->confirmedUids('donations'));
    $this->assertCount(1, $this->getMemberships($this->findContactByEmail('next@example.org')['id']));
  }

  public static function invalidDonationProvider(): array {
    return [
      'start date in the future' => [
        ['contract_start_date' => '2099-10-26'],
        "CRM_Core_Exception: [0: Invalid contract_start_date '2099-10-26'. Value must not be in the future",
      ],
      'no IBAN' => [
        ['bank_account_iban' => ''],
        'CRM_Core_Exception: [0: Could not create contract: IBAN is missing.',
      ],
      'amount not divisible' => [
        ['donation_amount_annual' => '100,00', 'direct_debit_interval' => 12],
        "CRM_Core_Exception: [0: Contract annual amount '100' not divisible by frequency 12.",
      ],
      'interval not dividing 12' => [
        ['donation_amount_annual' => '120,00', 'direct_debit_interval' => 5],
        "CRM_Core_Exception: [0: Invalid direct_debit_interval '5'. Value must be a divisor of 12",
      ],
      'unknown membership type' => [
        ['membership_type' => 'Unbekannt'],
        'CRM_Core_Exception: [0: Unknown membership type Unbekannt',
      ],
      'no membership type' => [
        ['membership_type' => ''],
        'CRM_Core_Exception: [0: Field membership_type cannot be empty',
      ],
      'one-off without start date' => [
        ['direct_debit_interval' => 0, 'contract_start_date' => NULL],
        "CRM_Core_Exception: [0: Invalid contract_start_date ''",
      ],
      'unknown order type' => [
        ['order_type' => 'Unbekannt'],
        "CRM_Core_Exception: [0: 'Unbekannt' is not a valid option for field order_type",
      ],
      'unknown shirt size' => [
        ['shirt_type' => 'T-Shirt Modell:Herren', 'shirt_size' => 'T-Shirt Größe:XXL'],
        "CRM_Core_Exception: [0: 'XXL' is not a valid option for field shirt_size",
      ],
      'invalid fundraiser code' => [
        ['fundraiser_code' => 'unknown'],
        'CRM_Core_Exception: [0: Could not create dialoger.',
      ],
    ];
  }

  /**
   * A PHP error is an import error of that donation only, also inside an
   * API3 call that opens a transaction.
   *
   * @dataProvider phpErrorProvider
   */
  public function testPhpErrorCreatesImportError(string $entity, string $action): void {
    $failing = $this->donation();
    $valid = $this->donation(['donor_email' => 'next@example.org']);
    $this->api->records['donations'] = [$failing, $valid];
    $this->failNextApiCall($entity, $action, new \TypeError('Something went wrong'));

    $this->assertTransactionUnchanged(function () {
      $this->runImport('DonutDonation');
    });

    $messages = $this->getImportErrorMessages();
    $this->assertCount(1, $messages);
    $this->assertStringStartsWith('TypeError: Something went wrong in ', $messages[0]);
    $this->assertStringContainsString('<h3>Backtrace:</h3>', $this->getImportErrors()[0]['details']);
    $this->assertSame([$valid['uid']], $this->api->confirmedUids('donations'));
    $this->assertCount(1, $this->getMemberships($this->findContactByEmail('next@example.org')['id']));
  }

  public static function phpErrorProvider(): array {
    return [
      'XCM' => ['Contact', 'getorcreate'],
      'contract (transactional)' => ['Contract', 'create'],
    ];
  }

  public function testMembershipTypeWithoutMapping(): void {
    $typeId = $this->createMembershipType('Landwirtschaft');
    $this->api->records['donations'] = [$this->donation(['membership_type' => 'Landwirtschaft'])];

    $this->runImport('DonutDonation');

    $this->assertNoImportErrors();
    $membership = $this->getMembership($this->findContactByEmail('snow@thewatch.example.org')['id']);
    $this->assertEquals($typeId, $membership['membership_type_id']);
  }

  /**
   * @dataProvider campaignProvider
   */
  public function testCampaign(string $source): void {
    $mappedCampaignId = $this->createCampaign('DDMAP', 'Direct Dialog Mapped');
    $externalCampaignId = $this->createCampaign('DDEXT', 'Direct Dialog External');
    // production stores the map with string keys and values
    \Civi::settings()->set('donutapp_campaign_map', ['261' => (string) $mappedCampaignId, '262' => '']);
    $values = [
      'param' => ['campaign_id' => 260],
      'unmapped (empty) value' => ['campaign_id' => 262],
      'map' => ['campaign_id' => 261],
      'external_campaign_id' => ['campaign_id' => 261, 'external_campaign_id' => (string) $externalCampaignId],
    ][$source];
    $expected = [
      'param' => $this->defaultCampaignId,
      'unmapped (empty) value' => $this->defaultCampaignId,
      'map' => $mappedCampaignId,
      'external_campaign_id' => $externalCampaignId,
    ][$source];
    $this->api->records['donations'] = [$this->donation($values)];

    $this->runImport('DonutDonation');

    $this->assertNoImportErrors();
    $contactId = $this->findContactByEmail('snow@thewatch.example.org')['id'];
    $membership = $this->getMembership($contactId);
    $this->assertEquals($expected, $membership['campaign_id']);
    $mandate = civicrm_api3('SepaMandate', 'getsingle', ['contact_id' => $contactId]);
    $this->assertEquals($expected, ContributionRecur::get(FALSE)
      ->addWhere('id', '=', $mandate['entity_id'])
      ->execute()
      ->single()['campaign_id']);
    $this->assertEquals($expected, $this->getActivities('Online_Mailing', $contactId)[0]['campaign_id']);
  }

  public static function campaignProvider(): array {
    return [
      'param' => ['param'],
      'unmapped (empty) value' => ['unmapped (empty) value'],
      'map' => ['map'],
      'external_campaign_id' => ['external_campaign_id'],
    ];
  }

  public function testWelcomeEmailActivity(): void {
    $this->api->records['donations'] = [$this->donation()];

    $this->runImport('DonutDonation');

    $this->assertNoImportErrors();
    $contactId = $this->findContactByEmail('snow@thewatch.example.org')['id'];
    $mailing = $this->getActivities('Online_Mailing', $contactId);
    $this->assertCount(1, $mailing);
    $this->assertSame('Wie war Ihr Gespräch?', $mailing[0]['subject']);
    $this->assertSame('2019-10-29 17:30:24', $mailing[0]['activity_date_time']);
    $this->assertSame('Completed', $mailing[0]['status_id:name']);
    $this->assertSame('email', $mailing[0]['medium_id:name']);
    $this->assertEquals($this->userContactId, $mailing[0]['source_contact_id']);
    $this->assertSame([
      'entity_id' => $mailing[0]['id'],
      'email' => 'snow@thewatch.example.org',
      'mailing_subject' => 'Wie war Ihr Gespräch?',
      'mailing_description' => NULL,
      'sender_name' => NULL,
      'mailing_type' => '2',
      'email_provider' => '2',
      'mailing_id' => NULL,
    ], $this->getCustomRow('email_information', $mailing[0]['id']));
    $contractSigned = $this->getActivities('Contract_Signed', $contactId)[0];
    $this->assertSame(
      ['entity_id' => $mailing[0]['id'], 'parent_activity_id' => $contractSigned['id']],
      $this->getCustomRow('activity_hierarchy', $mailing[0]['id'])
    );
    $this->assertSame([], $this->getActivities('Bounce', $contactId));
  }

  public function testNewsletterOptIn(): void {
    $existingContactId = $this->createContact('Snow', [
      'first_name' => 'Jon',
      'email_primary.email' => 'snow@thewatch.example.org',
      'do_not_email' => TRUE,
      'is_opt_out' => TRUE,
    ]);
    $this->api->records['donations'] = [
      $this->donation(['newsletter_optin' => '1']),
      $this->donation(['newsletter_optin' => '0', 'donor_email' => 'no-optin@example.org']),
      $this->donation(['newsletter_optin' => '1', 'donor_email' => NULL, 'donor_last_name' => 'No Email']),
    ];

    $this->runImport('DonutDonation');

    $this->assertNoImportErrors();
    $contact = Contact::get(FALSE)
      ->addSelect('do_not_email', 'is_opt_out')
      ->addWhere('id', '=', $existingContactId)
      ->execute()
      ->single();
    $this->assertFalse($contact['do_not_email']);
    $this->assertFalse($contact['is_opt_out']);
    $this->assertSame(['Community NL'], $this->getGroupTitles($existingContactId));
    $this->assertSame([], $this->getGroupTitles($this->findContactByEmail('no-optin@example.org')['id']));
    $noEmailId = Contact::get(FALSE)
      ->addWhere('last_name', '=', 'No Email')
      ->execute()
      ->single()['id'];
    $this->assertSame([], $this->getGroupTitles($noEmailId));
  }

  /**
   * Existing memberships stay as they are, removed and pending ones are
   * added.
   */
  public function testExistingGroupMemberships(): void {
    $contactId = $this->createContact('Snow', [
      'first_name' => 'Jon',
      'email_primary.email' => 'snow@thewatch.example.org',
    ]);
    $newsletterId = Group::get(FALSE)->addWhere('title', '=', 'Community NL')->execute()->single()['id'];
    $interestId = $this->createGroup('Tierfreunde');
    $topicId = $this->createGroup('Wald');
    $this->createCampaign('Wald', 'Wälder');
    foreach ([$newsletterId, $interestId] as $groupId) {
      GroupContact::create(FALSE)
        ->addValue('group_id', $groupId)
        ->addValue('contact_id', $contactId)
        ->addValue('status', 'Added')
        ->execute();
    }
    GroupContact::update(FALSE)
      ->addValue('status', 'Removed')
      ->addWhere('group_id', '=', $interestId)
      ->addWhere('contact_id', '=', $contactId)
      ->execute();
    GroupContact::create(FALSE)
      ->addValue('group_id', $topicId)
      ->addValue('contact_id', $contactId)
      ->addValue('status', 'Pending')
      ->execute();
    $this->api->records['donations'] = [
      $this->donation(['newsletter_optin' => '1', 'interest_group' => 'Tierfreunde', 'topic_group' => 'Wald']),
    ];

    $this->runImport('DonutDonation');

    $this->assertNoImportErrors();
    $this->assertSame(['Community NL', 'Tierfreunde', 'Wald'], $this->getGroupTitles($contactId));
    $history = function (int $groupId) use ($contactId) {
      return SubscriptionHistory::get(FALSE)
        ->addWhere('group_id', '=', $groupId)
        ->addWhere('contact_id', '=', $contactId)
        ->addOrderBy('id')
        ->execute()
        ->column('status');
    };
    $this->assertSame(['Added'], $history($newsletterId));
    $this->assertSame(['Added', 'Removed', 'Added'], $history($interestId));
    $this->assertSame(['Pending', 'Added'], $history($topicId));
  }

  public function testInterestAndTopicGroups(): void {
    $this->createGroup('Tierfreunde');
    $this->createGroup('Biodiversität');
    $this->createGroup('Wald');
    $mappedCampaignId = $this->createCampaign('Biodiversit_t', 'Biodiversität');
    $directCampaignId = $this->createCampaign('Wald', 'Wälder');
    \Civi::settings()->set('donutapp_topic_campaign_map', ['Biodiversität' => 'Biodiversit_t']);
    $this->api->records['donations'] = [
      $this->donation(['interest_group' => 'Tierfreunde', 'topic_group' => 'Biodiversität']),
      $this->donation(['donor_email' => 'direct@example.org', 'topic_group' => 'Wald']),
    ];

    $this->runImport('DonutDonation');

    $this->assertNoImportErrors();
    $contactId = $this->findContactByEmail('snow@thewatch.example.org')['id'];
    $this->assertSame(['Biodiversität', 'Tierfreunde'], $this->getGroupTitles($contactId));
    $this->assertEquals($mappedCampaignId, $this->getActivities('Contract_Signed', $contactId)[0]['engagement_campaign.engagement_campaign']);
    $directId = $this->findContactByEmail('direct@example.org')['id'];
    $this->assertSame(['Wald'], $this->getGroupTitles($directId));
    $this->assertEquals($directCampaignId, $this->getActivities('Contract_Signed', $directId)[0]['engagement_campaign.engagement_campaign']);
  }

  public function testUnknownTopicCampaignCreatesImportError(): void {
    $this->createGroup('Meere');
    $this->api->records['donations'] = [$this->donation(['topic_group' => 'Meere'])];

    $this->runImport('DonutDonation');

    $this->assertSame(
      ["CRM_Core_Exception: [0: Cannot find engagement campaign for topic group 'Meere'"],
      $this->getImportErrorMessages()
    );
    $this->assertSame([], $this->api->confirmedUids('donations'));
  }

  public function testUnknownGroupCreatesImportError(): void {
    $this->api->records['donations'] = [$this->donation(['interest_group' => 'Unbekannt'])];

    $this->runImport('DonutDonation');

    $this->assertCount(1, $this->getImportErrorMessages());
    $this->assertSame([], $this->api->confirmedUids('donations'));
  }

  /**
   * @dataProvider webshopOrderProvider
   */
  public function testWebshopOrder(array $values, ?string $orderType, ?string $shirtType, ?string $shirtSize, bool $oneOff = FALSE): void {
    \Civi::settings()->set('donutapp_order_type_map', [
      'default' => 'T-Shirt: Planet Whale',
      'Förder:in' => 'Tasche',
    ]);
    $this->api->records['donations'] = [$this->donation($values)];

    $this->runImport('DonutDonation');

    $this->assertNoImportErrors();
    $contactId = $this->findContactByEmail('snow@thewatch.example.org')['id'];
    $orders = $this->getActivities('Webshop Order', $contactId);
    if ($orderType === NULL) {
      $this->assertSame([], $orders);
      return;
    }
    $this->assertCount(1, $orders);
    $this->assertSame('Scheduled', $orders[0]['status_id:name']);
    $this->assertEquals($this->defaultCampaignId, $orders[0]['campaign_id']);
    $mandate = civicrm_api3('SepaMandate', 'getsingle', ['contact_id' => $contactId]);
    $expected = [
      'order_type' => $orderType,
      'shirt_type' => $shirtType,
      'shirt_size' => $shirtSize,
      'order_count' => 1,
      'linked_membership' => $oneOff ? NULL : $this->getMembership($contactId)['id'],
      'linked_contribution' => $oneOff ? (int) $mandate['entity_id'] : NULL,
    ];
    $row = array_intersect_key($this->getCustomRow('webshop_information', $orders[0]['id']), $expected);
    ksort($expected);
    ksort($row);
    $this->assertSame($expected, $row);
  }

  public static function webshopOrderProvider(): array {
    return [
      'no order' => [[], NULL, NULL, NULL],
      'shirt type without size' => [['shirt_type' => 'T-Shirt Modell:Herren'], NULL, NULL, NULL],
      'shirt, order type by membership type' => [
        ['shirt_type' => 'T-Shirt Modell:Herren', 'shirt_size' => 'T-Shirt Größe:M'],
        '12', 'M', 'M',
      ],
      'shirt, default order type' => [
        ['membership_type' => 'Förderer', 'shirt_type' => 'T-Shirt Modell:Damen', 'shirt_size' => 'T-Shirt Größe:XL'],
        '11', 'W', 'XL',
      ],
      'order type in donation' => [
        ['order_type' => 'T-Shirt: Planet Whale'],
        '11', NULL, NULL,
      ],
      'order type label' => [
        ['order_type' => 'T-Shirt: Regenbogen Taube', 'shirt_type' => 'T-Shirt Modell:Herren', 'shirt_size' => 'T-Shirt Größe:L'],
        '40', 'M', 'L',
      ],
      'order type name' => [
        ['order_type' => 'T_Shirt_Regenbogen_Taube'],
        '40', NULL, NULL,
      ],
      'one-off donation' => [
        ['direct_debit_interval' => 0, 'order_type' => 'Tasche'],
        '12', NULL, NULL, TRUE,
      ],
    ];
  }

  public function testOneOffDonation(): void {
    $donation = $this->donation([
      'direct_debit_interval' => 0,
      'donation_amount_annual' => '150,00',
      'person_id' => 'GT654321',
      'newsletter_optin' => '1',
    ]);
    $this->api->records['donations'] = [$donation];

    $this->runImport('DonutDonation');

    $this->assertNoImportErrors();
    $contactId = $this->findContactByEmail('snow@thewatch.example.org')['id'];
    $this->assertSame([], $this->getMemberships($contactId));
    $mandate = civicrm_api3('SepaMandate', 'getsingle', ['contact_id' => $contactId]);
    $this->assertSame('civicrm_contribution', $mandate['entity_table']);
    $this->assertSame('OOFF', $mandate['type']);
    $this->assertSame('OOFF', $mandate['status']);
    $this->assertSame('AT611904300234573201', $mandate['iban']);
    $this->assertSame('2019-10-29 17:30:24', $mandate['date']);
    $contribution = Contribution::get(FALSE)
      ->addSelect('total_amount', 'receive_date', 'campaign_id', 'financial_type_id:name',
        'contribution_information.channel', 'contribution_information.contract_number',
        'contribution_information.contribution_file', 'contribution_information.dialoger')
      ->addWhere('id', '=', $mandate['entity_id'])
      ->execute()
      ->single();
    $this->assertSame(150.0, (float) $contribution['total_amount']);
    $this->assertSame('2019-10-26 00:00:00', $contribution['receive_date']);
    $this->assertSame($this->defaultCampaignId, $contribution['campaign_id']);
    $this->assertSame('Donation', $contribution['financial_type_id:name']);
    $this->assertSame('F2F', $contribution['contribution_information.channel']);
    $this->assertSame('GT654321', $contribution['contribution_information.contract_number']);
    $this->assertSame($this->dialogerId, $contribution['contribution_information.dialoger']);
    $this->assertFileContent($contribution['contribution_information.contribution_file'], CRM_Donutapp_Test_FakeFormunautsApi::pdfFor($donation['pdf']));

    // the welcome email belongs to the Contribution activity
    $mailing = $this->getActivities('Online_Mailing', $contactId)[0];
    $contributionActivity = Activity::get(FALSE)
      ->addWhere('activity_type_id:name', '=', 'Contribution')
      ->addWhere('source_record_id', '=', $contribution['id'])
      ->execute()
      ->single();
    $this->assertSame(
      ['entity_id' => $mailing['id'], 'parent_activity_id' => $contributionActivity['id']],
      $this->getCustomRow('activity_hierarchy', $mailing['id'])
    );
    $this->assertSame(['Community NL'], $this->getGroupTitles($contactId));
    $this->assertSame([$donation['uid']], $this->api->confirmedUids('donations'));
  }

  public function testOneOffDonationWithKnownContractNumberCreatesImportError(): void {
    $this->api->records['donations'] = [
      $this->donation(['direct_debit_interval' => 0, 'person_id' => 'GT777']),
    ];
    $this->runImport('DonutDonation');
    $this->assertNoImportErrors();

    $this->api->records['donations'] = [
      $this->donation(['direct_debit_interval' => 0, 'person_id' => 'GT777', 'donor_email' => 'again@example.org']),
    ];
    $this->runImport('DonutDonation');

    $this->assertSame(
      ["CRM_Core_Exception: [0: A contribution with contract_number 'GT777' already exists."],
      $this->getImportErrorMessages()
    );
  }

  /**
   * @dataProvider onHoldProvider
   */
  public function testOnHoldDonationsAreSkipped(array $values, bool $imported): void {
    $donation = $this->donation($values);
    $this->api->records['donations'] = [$donation];

    $this->runImport('DonutDonation');

    $this->assertNoImportErrors();
    $count = Contact::get(FALSE)
      ->addWhere('email_primary.email', '=', 'snow@thewatch.example.org')
      ->execute()
      ->count();
    $this->assertSame($imported ? 1 : 0, $count);
    $this->assertSame($imported ? [$donation['uid']] : [], $this->api->confirmedUids('donations'));
  }

  /**
   * The on-hold rules are shared with petitions (see PetitionImportTest).
   */
  public static function onHoldProvider(): array {
    return [
      'on_hold true' => [['on_hold' => TRUE, 'status' => 'approved'], FALSE],
      'status pending' => [['on_hold' => NULL, 'status' => 'pending'], FALSE],
      'status live' => [['on_hold' => NULL, 'status' => 'live'], TRUE],
      'welcome email queued, created 10 minutes ago' => [
        ['welcome_email_status' => 'queued', 'createtime' => gmdate('Y-m-d\TH:i:s.000000\Z', strtotime('-10 minutes'))],
        FALSE,
      ],
      'welcome email queued, created 2 hours ago' => [
        ['welcome_email_status' => 'queued', 'createtime' => gmdate('Y-m-d\TH:i:s.000000\Z', strtotime('-2 hours'))],
        TRUE,
      ],
    ];
  }

  public function testConfirmParameter(): void {
    $this->api->records['donations'] = [$this->donation()];

    $this->runImport('DonutDonation', ['confirm' => 0]);

    $this->assertNoImportErrors();
    $this->assertCount(1, $this->getMemberships($this->findContactByEmail('snow@thewatch.example.org')['id']));
    $this->assertSame([], $this->api->confirmedUids('donations'));
  }

  private function getMembership(int $contactId): array {
    $memberships = $this->getMemberships($contactId);
    $this->assertCount(1, $memberships);
    return $memberships[0];
  }

  private function getMemberships(int $contactId): array {
    return (array) Membership::get(FALSE)
      ->addSelect('*', 'membership_general.*', 'membership_payment.*')
      ->addWhere('contact_id', '=', $contactId)
      ->execute();
  }

  private function assertFileContent(int $fileId, string $content): void {
    $file = File::get(FALSE)
      ->addWhere('id', '=', $fileId)
      ->execute()
      ->single();
    $this->assertSame('application/pdf', $file['mime_type']);
    $this->assertSame($content, file_get_contents(CRM_Core_Config::singleton()->customFileUploadDir . $file['uri']));
  }

}
