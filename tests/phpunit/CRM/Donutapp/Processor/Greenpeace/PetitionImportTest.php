<?php

use Civi\Api4\Contact;
use Civi\Api4\Survey;

/**
 * DonutPetition.import: petition signatures through Engage.signpetition.
 *
 * @group headless
 */
class CRM_Donutapp_Processor_Greenpeace_PetitionImportTest extends CRM_Donutapp_Test_DonutappTestCase {

  /**
   * gpapi treats petition IDs above 100000 as case types. Production's
   * surveys have low IDs. Test databases on 6.x start the IDs higher.
   */
  private const SURVEY_ID = 14;

  /**
   * @var int
   */
  private $surveyId;

  /**
   * @var string
   */
  private $timezone;

  public function setUp(): void {
    parent::setUp();
    $this->timezone = date_default_timezone_get();
    date_default_timezone_set('Europe/Vienna');
    $surveyId = Survey::create(FALSE)
      ->addValue('title', 'Save the Whales')
      ->addValue('activity_type_id:name', 'Petition')
      ->execute()
      ->single()['id'];
    $this->surveyId = self::SURVEY_ID;
    CRM_Core_DAO::executeQuery('UPDATE civicrm_survey SET id = %1 WHERE id = %2', [
      1 => [$this->surveyId, 'Integer'],
      2 => [$surveyId, 'Integer'],
    ]);
  }

  public function tearDown(): void {
    date_default_timezone_set($this->timezone);
    parent::tearDown();
  }

  public function testPetitionIsSigned(): void {
    $petition = $this->petition([
      'uid' => 12345,
      'petition_id' => (string) $this->surveyId,
      'donor_street' => ' Landstraße ',
      'donor_house_number' => ' 13 ',
      'newsletter_optin' => '1',
    ]);
    $this->api->records['petitions'] = [$petition];

    $this->runImport('DonutPetition');

    $this->assertNoImportErrors();
    $this->assertSame([
      [
        'gender_id' => 'female',
        'prefix_id' => 2,
        'first_name' => 'Jon',
        'last_name' => 'Snow',
        'birth_date' => '1961-11-14',
        'campaign_id' => (string) $this->defaultCampaignId,
        'medium_id' => CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'medium_id', 'in_person'),
        'petition_id' => (string) $this->surveyId,
        'street_address' => 'Landstraße 13',
        'postal_code' => '1234',
        'city' => 'Castle Black',
        'country' => 'AT',
        'signature_date' => '20191029173024',
        'email' => 'snow@thewatch.example.org',
        'newsletter' => 1,
        'phone' => '+43664123456',
        'petition_dialoger' => $this->dialogerId,
      ],
    ], $this->getApiCallParams('Engage', 'signpetition'));

    $contactId = $this->findContactByEmail('snow@thewatch.example.org')['id'];
    $signature = $this->getActivities('Petition', $contactId);
    $this->assertCount(1, $signature);
    $this->assertSame('Save the Whales', $signature[0]['subject']);
    $this->assertSame('2019-10-29 17:30:24', $signature[0]['activity_date_time']);
    $this->assertEquals($this->defaultCampaignId, $signature[0]['campaign_id']);
    $this->assertEquals($this->surveyId, $signature[0]['source_record_id']);
    $this->assertEquals($this->dialogerId, $signature[0]['petition_information.petition_dialoger']);
    $this->assertSame(['Community NL', 'Donation Info'], $this->getGroupTitles($contactId));

    $mailing = $this->getActivities('Online_Mailing', $contactId);
    $this->assertCount(1, $mailing);
    $this->assertSame('Danke für Ihre Unterstützung', $mailing[0]['subject']);
    $this->assertSame('2019-10-29 17:30:24', $mailing[0]['activity_date_time']);
    $this->assertEquals($this->defaultCampaignId, $mailing[0]['campaign_id']);
    $this->assertSame([
      'entity_id' => $mailing[0]['id'],
      'email' => 'snow@thewatch.example.org',
      'mailing_subject' => 'Danke für Ihre Unterstützung',
      'mailing_description' => NULL,
      'sender_name' => NULL,
      'mailing_type' => '2',
      'email_provider' => '2',
      'mailing_id' => NULL,
    ], $this->getCustomRow('email_information', $mailing[0]['id']));
    $this->assertSame(
      ['entity_id' => $mailing[0]['id'], 'parent_activity_id' => $signature[0]['id']],
      $this->getCustomRow('activity_hierarchy', $mailing[0]['id'])
    );
    $this->assertSame([12345], $this->api->confirmedUids('petitions'));
  }

  public function testOptionalDonorData(): void {
    $this->api->records['petitions'] = [
      $this->petition([
        'petition_id' => (string) $this->surveyId,
        'donor_email' => ' ',
        'donor_mobile' => ' ',
        'donor_phone' => ' +4312345678 ',
        'donor_street' => NULL,
        'donor_house_number' => NULL,
        'newsletter_optin' => '1',
      ]),
    ];

    $this->runImport('DonutPetition');

    $this->assertNoImportErrors();
    $params = $this->getApiCallParams('Engage', 'signpetition')[0];
    $this->assertSame('+4312345678', $params['phone']);
    $this->assertSame('', $params['street_address']);
    $this->assertArrayNotHasKey('email', $params);
    $this->assertArrayNotHasKey('newsletter', $params);
  }

  public function testPetitionWithoutPhoneAndEmailIsDiscarded(): void {
    $petition = $this->petition([
      'petition_id' => (string) $this->surveyId,
      'donor_email' => '',
      'donor_mobile' => NULL,
      'donor_phone' => ' ',
      'donor_last_name' => 'Discard',
    ]);
    $this->api->records['petitions'] = [$petition];

    $this->runImport('DonutPetition');

    $this->assertNoImportErrors();
    $this->assertSame([], $this->getApiCallParams('Engage', 'signpetition'));
    $this->assertSame(0, Contact::get(FALSE)->addWhere('last_name', '=', 'Discard')->execute()->count());
    $this->assertSame([$petition['uid']], $this->api->confirmedUids('petitions'));
  }

  public function testPetitionWithInvalidFundraiserCodeHasNoDialoger(): void {
    $this->api->records['petitions'] = [
      $this->petition(['petition_id' => (string) $this->surveyId, 'fundraiser_code' => 'unknown']),
    ];

    $this->runImport('DonutPetition');

    $this->assertNoImportErrors();
    $this->assertArrayNotHasKey('petition_dialoger', $this->getApiCallParams('Engage', 'signpetition')[0]);
    $contactId = $this->findContactByEmail('snow@thewatch.example.org')['id'];
    $this->assertNull($this->getActivities('Petition', $contactId)[0]['petition_information.petition_dialoger']);
  }

  public function testMappedCampaign(): void {
    $mappedCampaignId = $this->createCampaign('DDMAP', 'Direct Dialog Mapped');
    \Civi::settings()->set('donutapp_campaign_map', ['261' => (string) $mappedCampaignId]);
    $this->api->records['petitions'] = [
      $this->petition(['petition_id' => (string) $this->surveyId, 'campaign_id' => 261]),
    ];

    $this->runImport('DonutPetition');

    $this->assertNoImportErrors();
    $contactId = $this->findContactByEmail('snow@thewatch.example.org')['id'];
    $this->assertEquals($mappedCampaignId, $this->getActivities('Petition', $contactId)[0]['campaign_id']);
    $this->assertEquals($mappedCampaignId, $this->getActivities('Online_Mailing', $contactId)[0]['campaign_id']);
  }

  /**
   * @dataProvider genderProvider
   */
  public function testGenderAndPrefix(?int $salutation, ?int $sex, ?string $gender, ?int $prefix): void {
    $this->api->records['petitions'] = [
      $this->petition(['petition_id' => (string) $this->surveyId, 'donor_salutation' => $salutation, 'donor_sex' => $sex]),
    ];

    $this->runImport('DonutPetition');

    $this->assertNoImportErrors();
    $params = $this->getApiCallParams('Engage', 'signpetition')[0];
    $this->assertSame($gender, $params['gender_id']);
    $this->assertSame($prefix, $params['prefix_id']);
  }

  public static function genderProvider(): array {
    return [
      'salutation male' => [1, 2, 'male', 3],
      'salutation female' => [2, 1, 'female', 2],
      'salutation other' => [5, 1, 'other', NULL],
      'unknown salutation' => [3, 1, NULL, NULL],
      'no salutation, sex male' => [NULL, 1, 'male', 3],
      'no salutation, sex female' => [NULL, 2, 'female', 2],
      'nothing' => [NULL, NULL, NULL, NULL],
    ];
  }

  /**
   * @dataProvider welcomeEmailStatusProvider
   */
  public function testWelcomeEmailStatus(string $status, bool $mailing, ?string $bounceType): void {
    $this->api->records['petitions'] = [
      $this->petition(['petition_id' => (string) $this->surveyId, 'welcome_email_status' => $status]),
    ];

    $this->runImport('DonutPetition');

    $this->assertNoImportErrors();
    $contactId = $this->findContactByEmail('snow@thewatch.example.org')['id'];
    $mailings = $this->getActivities('Online_Mailing', $contactId);
    $this->assertCount($mailing ? 1 : 0, $mailings);
    $bounces = $this->getActivities('Bounce', $contactId);
    if (!$bounceType) {
      $this->assertSame([], $bounces);
      return;
    }
    $this->assertCount(1, $bounces);
    $this->assertSame($bounceType, $bounces[0]['subject']);
    $this->assertSame('2019-10-29 17:30:24', $bounces[0]['activity_date_time']);
    $this->assertSame('Completed', $bounces[0]['status_id:name']);
    $this->assertSame('email', $bounces[0]['medium_id:name']);
    $this->assertEquals($this->defaultCampaignId, $bounces[0]['campaign_id']);
    $this->assertSame([
      'entity_id' => $bounces[0]['id'],
      'bounce_type' => $bounceType === 'Hardbounce' ? '1' : '2',
      'email_provider' => '2',
      'email' => 'snow@thewatch.example.org',
    ], $this->getCustomRow('bounce_information', $bounces[0]['id']));
    $this->assertSame(
      ['entity_id' => $bounces[0]['id'], 'parent_activity_id' => $mailings[0]['id']],
      $this->getCustomRow('activity_hierarchy', $bounces[0]['id'])
    );
  }

  public static function welcomeEmailStatusProvider(): array {
    return [
      'sent' => ['sent', TRUE, NULL],
      'open' => ['open', TRUE, NULL],
      'spam' => ['spam', TRUE, NULL],
      'click' => ['click', TRUE, NULL],
      'bounce' => ['bounce', TRUE, 'Softbounce'],
      'hard_bounce' => ['hard_bounce', TRUE, 'Hardbounce'],
      'queued' => ['queued', FALSE, NULL],
      'failed' => ['failed', FALSE, NULL],
      'blocked' => ['blocked', FALSE, NULL],
      'retrying' => ['retrying', FALSE, NULL],
      'empty' => ['', FALSE, NULL],
    ];
  }

  public function testUnknownWelcomeEmailStatusCreatesImportError(): void {
    $this->api->records['petitions'] = [
      $this->petition(['petition_id' => (string) $this->surveyId, 'welcome_email_status' => 'delivered']),
    ];

    $this->runImport('DonutPetition');

    $this->assertSame(
      ["CRM_Core_Exception: [0: Unknown value 'delivered' for welcome_email_status"],
      $this->getImportErrorMessages()
    );
    $this->assertSame([], $this->api->confirmedUids('petitions'));
  }

  /**
   * @dataProvider onHoldProvider
   */
  public function testOnHoldPetitionsAreSkipped(array $values, bool $imported): void {
    $petition = $this->petition($values + ['petition_id' => (string) $this->surveyId]);
    $this->api->records['petitions'] = [$petition];

    $this->runImport('DonutPetition');

    $this->assertNoImportErrors();
    $this->assertCount($imported ? 1 : 0, $this->getApiCallParams('Engage', 'signpetition'));
    $this->assertSame($imported ? [$petition['uid']] : [], $this->api->confirmedUids('petitions'));
  }

  public static function onHoldProvider(): array {
    return [
      'on_hold true' => [['on_hold' => TRUE, 'status' => 'approved'], FALSE],
      'on_hold false' => [['on_hold' => FALSE, 'status' => 'pending'], TRUE],
      'status none' => [['on_hold' => NULL, 'status' => 'none'], TRUE],
      'status approved' => [['on_hold' => NULL, 'status' => 'approved'], TRUE],
      'status conditionally-approved' => [['on_hold' => NULL, 'status' => 'conditionally-approved'], TRUE],
      'status live' => [['on_hold' => NULL, 'status' => 'live'], TRUE],
      'status pending' => [['on_hold' => NULL, 'status' => 'pending'], FALSE],
      // the welcome email is still being sent: wait up to an hour for its status
      'welcome email queued, created 10 minutes ago' => [
        ['welcome_email_status' => 'queued', 'createtime' => gmdate('Y-m-d\TH:i:s.000000\Z', strtotime('-10 minutes'))],
        FALSE,
      ],
      'welcome email retrying, created 10 minutes ago' => [
        ['welcome_email_status' => 'retrying', 'createtime' => gmdate('Y-m-d\TH:i:s.000000\Z', strtotime('-10 minutes'))],
        FALSE,
      ],
      'welcome email sent, created 10 minutes ago' => [
        ['welcome_email_status' => 'sent', 'createtime' => gmdate('Y-m-d\TH:i:s.000000\Z', strtotime('-10 minutes'))],
        TRUE,
      ],
      'welcome email queued, created 2 hours ago' => [
        ['welcome_email_status' => 'queued', 'createtime' => gmdate('Y-m-d\TH:i:s.000000\Z', strtotime('-2 hours'))],
        TRUE,
      ],
    ];
  }

  public function testFailedSignatureCreatesImportError(): void {
    $petition = $this->petition(['petition_id' => '999999']);
    $valid = $this->petition(['petition_id' => (string) $this->surveyId, 'donor_email' => 'valid@example.org']);
    $this->api->records['petitions'] = [$petition, $valid];

    $this->runImport('DonutPetition');

    // gpapi records its own import error for the failed call
    $errors = array_values(array_filter($this->getImportErrors(), function ($error) {
      return $error['subject'] === 'DonutApp Petition Error';
    }));
    $this->assertCount(1, $errors);
    $this->assertStringContainsString('[uid] => ' . $petition['uid'], $errors[0]['details']);
    $this->assertSame([$valid['uid']], $this->api->confirmedUids('petitions'));
  }

  /**
   * A PHP error is an import error of that petition only.
   */
  public function testPhpErrorCreatesImportError(): void {
    $failing = $this->petition(['petition_id' => (string) $this->surveyId]);
    $valid = $this->petition(['petition_id' => (string) $this->surveyId, 'donor_email' => 'next@example.org']);
    $this->api->records['petitions'] = [$failing, $valid];
    $this->failNextApiCall('Engage', 'signpetition', new \Error('Something went wrong'));

    $this->assertTransactionUnchanged(function () {
      $this->runImport('DonutPetition');
    });

    $messages = $this->getImportErrorMessages();
    $this->assertCount(1, $messages);
    $this->assertStringStartsWith('Error: Something went wrong in ', $messages[0]);
    $this->assertSame([$valid['uid']], $this->api->confirmedUids('petitions'));
  }

  public function testConfirmParameter(): void {
    $this->api->records['petitions'] = [
      $this->petition(['petition_id' => (string) $this->surveyId]),
      $this->petition(['petition_id' => (string) $this->surveyId, 'donor_email' => '', 'donor_mobile' => '']),
    ];

    $this->runImport('DonutPetition', ['confirm' => 0]);

    $this->assertNoImportErrors();
    $this->assertCount(1, $this->getApiCallParams('Engage', 'signpetition'));
    $this->assertSame([], $this->api->confirmedUids('petitions'));
  }

}
