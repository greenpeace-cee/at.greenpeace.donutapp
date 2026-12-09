<?php

use Civi\Api4\Activity;
use Civi\Api4\Campaign;
use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\Group;
use Civi\Api4\GroupContact;
use Civi\Api4\MembershipType;
use Civi\Api4\OptionGroup;
use Civi\Api4\OptionValue;
use Civi\Test\CiviEnvBuilder;
use Civi\Test\HeadlessInterface;
use Civi\Test\TransactionalInterface;

/**
 * Base class for headless donutapp tests.
 *
 * Installs the extensions the importers call into and the site configuration
 * they rely on (custom groups, activity types, XCM profiles, SEPA creditor).
 *
 * @group headless
 */
abstract class CRM_Donutapp_Test_DonutappTestCase extends \PHPUnit\Framework\TestCase implements HeadlessInterface, TransactionalInterface {

  protected const CLIENT_ID = 'client-id';
  protected const CLIENT_SECRET = 'client-secret';
  protected const CREDITOR_IBAN = 'AT483200000012345864';

  /**
   * @var \CRM_Donutapp_Test_FakeFormunautsApi
   */
  protected $api;

  /**
   * Campaign passed as campaign_id to the import APIs.
   *
   * @var int
   */
  protected $defaultCampaignId;

  /**
   * Campaign with external_identifier "DD", used as source of new dialogers.
   *
   * @var int
   */
  protected $ddCampaignId;

  /**
   * Logged-in contact.
   *
   * @var int
   */
  protected $userContactId;

  /**
   * Existing dialoger with dialoger ID 1337.
   *
   * @var int
   */
  protected $dialogerId;

  /**
   * API3 calls made during the test, as [entity, action, params], with the
   * params as the caller passed them.
   *
   * @var array
   */
  protected $apiCalls = [];

  /**
   * @var callable
   */
  private $apiCallRecorder;

  /**
   * @var int
   */
  private $nextUid = 100000;

  /**
   * Files in the upload directory before the test.
   *
   * @var string[]
   */
  private $uploadedFiles;

  public function setUpHeadless(): CiviEnvBuilder {
    return \Civi\Test::headless()
      ->callback([self::class, 'createSiteActivityTypes'], 'site-activity-types-v2')
      // Called by the importers: xcm (Contact.getorcreate), gpapi
      // (Engage.signpetition), contract (Contract.create, BankingLogic), sepa
      // (SepaMandate.createfull), identitytracker (Contact.findbyidentity),
      // greenpeace_contribute (contribution_information, Contribution
      // activity), streetimport (import error activity type), webshoptools
      // (Webshop Order hook). normalize is checked by verifySetup().
      // Requirements: contract needs sepa and banking; gpapi needs
      // streetimport, xcm, normalize, contract and identitytracker;
      // streetimport needs identitytracker, banking and sepa;
      // greenpeace_contribute needs banking.
      ->install([
        'de.systopia.xcm',
        'com.cividesk.normalize',
        'de.systopia.identitytracker',
        'org.project60.sepa',
        'org.project60.banking',
        'de.systopia.contract',
        'be.aivl.streetimport',
        'at.greenpeace.gpapi',
        'greenpeace_contribute',
        'webshoptools',
      ])
      ->installMe(__DIR__)
      ->callback([self::class, 'createSiteConfiguration'], 'site-configuration-v8')
      ->apply();
  }

  /**
   * Components and activity types production has before the extensions are
   * installed. Managed custom groups of the extensions extend them (gpapi's
   * source_contact_data: Open Case, Petition, Webshop Order, Ratgeber
   * verschickt, anonymisation_request).
   */
  public static function createSiteActivityTypes(): void {
    \CRM_Core_BAO_ConfigSetting::enableComponent('CiviCampaign');
    \CRM_Core_BAO_ConfigSetting::enableComponent('CiviCase');
    $activityTypes = [
      'Online_Mailing' => 'Online Mailing',
      'Bounce' => 'Bounce',
      'Webshop Order' => 'Webshop Order',
      'Ratgeber verschickt' => 'Ratgeber verschickt',
      'anonymisation_request' => 'Anonymisation Request',
    ];
    foreach ($activityTypes as $name => $label) {
      self::createOptionValue('activity_type', $name, $label);
    }
  }

  /**
   * Site configuration that production has and no extension creates.
   *
   * Creates only what doesn't exist: later versions of dependencies manage
   * some of it (webshoptools: webshop_information and its option groups).
   */
  public static function createSiteConfiguration(): void {
    self::createOptionGroup('email_provider', ['Mailingwork' => '1', 'Formunauts' => '2']);
    self::createOptionGroup('mailing_type', ['Standard' => '1', 'Transactional' => '2', 'Campaign' => '3']);
    self::createOptionGroup('bounce_type', ['Hardbounce' => '1', 'Softbounce' => '2']);
    self::createOptionGroup('order_type', ['T-Shirt: Planet Whale' => '11', 'Tasche' => '12']);
    // production's order types often have a name that differs from the label
    self::createOptionValue('order_type', 'T_Shirt_Regenbogen_Taube', 'T-Shirt: Regenbogen Taube', '40');
    self::createOptionGroup('shirt_type', ['Herren' => 'M', 'Damen' => 'W', 'Kinder' => 'C']);
    self::createOptionGroup('shirt_size', ['S' => 'S', 'M' => 'M', 'L' => 'L', 'XL' => 'XL']);

    self::createCustomGroup('dialoger_data', 'Individual', ['Dialoger'], [
      'dialoger_id' => ['data_type' => 'String', 'html_type' => 'Text'],
      'dialoger_country' => ['data_type' => 'Country', 'html_type' => 'Select'],
      'dialoger_province' => ['data_type' => 'StateProvince', 'html_type' => 'Select'],
      'dialoger_start_date' => ['data_type' => 'Date', 'html_type' => 'Select Date'],
      'dialoger_end_date' => ['data_type' => 'Date', 'html_type' => 'Select Date'],
    ]);
    self::createCustomGroup('activity_hierarchy', 'Activity', NULL, [
      'parent_activity_id' => ['data_type' => 'Int', 'html_type' => 'Text'],
    ]);
    self::createCustomGroup('email_information', 'Activity', ['Online_Mailing'], [
      'email' => ['data_type' => 'String', 'html_type' => 'Text'],
      'mailing_subject' => ['data_type' => 'String', 'html_type' => 'Text'],
      'mailing_description' => ['data_type' => 'String', 'html_type' => 'Text'],
      'sender_name' => ['data_type' => 'String', 'html_type' => 'Text'],
      'mailing_type' => ['data_type' => 'String', 'html_type' => 'Select', 'option_group_id:name' => 'mailing_type'],
      'email_provider' => ['data_type' => 'String', 'html_type' => 'Select', 'option_group_id:name' => 'email_provider'],
      'mailing_id' => ['data_type' => 'String', 'html_type' => 'Text'],
    ]);
    self::createCustomGroup('bounce_information', 'Activity', ['Bounce'], [
      'bounce_type' => ['data_type' => 'String', 'html_type' => 'Select', 'option_group_id:name' => 'bounce_type'],
      'email_provider' => ['data_type' => 'String', 'html_type' => 'Select', 'option_group_id:name' => 'email_provider'],
      'email' => ['data_type' => 'String', 'html_type' => 'Text'],
    ]);
    self::createCustomGroup('webshop_information', 'Activity', ['Webshop Order'], [
      'order_type' => ['data_type' => 'String', 'html_type' => 'Select', 'option_group_id:name' => 'order_type'],
      'shirt_type' => ['data_type' => 'String', 'html_type' => 'Select', 'option_group_id:name' => 'shirt_type'],
      'shirt_size' => ['data_type' => 'String', 'html_type' => 'Select', 'option_group_id:name' => 'shirt_size'],
      'order_count' => ['data_type' => 'Int', 'html_type' => 'Text', 'default_value' => '1'],
      'linked_membership' => ['data_type' => 'Int', 'html_type' => 'Text'],
      'linked_contribution' => ['data_type' => 'Int', 'html_type' => 'Text'],
    ]);

    // gpapi stores emails and phones with location type 1. Production has it.
    // Test databases on 6.x start the IDs elsewhere.
    if (!\CRM_Core_DAO::singleValueQuery('SELECT COUNT(*) FROM civicrm_location_type WHERE id = 1')) {
      \CRM_Core_DAO::executeQuery("INSERT INTO civicrm_location_type (id, name, display_name, is_reserved, is_active, is_default)
        VALUES (1, 'Location_1', 'Location 1', 0, 1, 0)");
    }

    // identitytracker maps dialoger_data.dialoger_id to identifier type "dialoger_id"
    OptionValue::create(FALSE)
      ->addValue('option_group_id:name', 'contact_id_history_type')
      ->addValue('name', 'dialoger_id')
      ->addValue('label', 'Dialoger ID')
      ->addValue('value', 'dialoger_id')
      ->execute();
    $dialogerIdField = CustomField::get(FALSE)
      ->addWhere('custom_group_id:name', '=', 'dialoger_data')
      ->addWhere('name', '=', 'dialoger_id')
      ->execute()
      ->single();
    \Civi::settings()->set('identitytracker_mapping', [$dialogerIdField['id'] => 'dialoger_id']);

    // XCM profiles used by the importers (DD) and by gpapi (engagement)
    $config = \CRM_Xcm_Configuration::getConfigProfile();
    $options = $config->getOptions();
    $options['default_location_type'] = \CRM_Core_BAO_LocationType::getDefault()->id;
    $options['fill_details'] = ['email', 'phone'];
    $options['fill_details_primary'] = 1;
    $options['match_contact_id'] = 1;
    $config->setRules(['CRM_Xcm_Matcher_EmailFullNameMatcher']);
    // without a phone type, normalize's phone hook reads an undefined index
    $options['primary_phone_type'] = \CRM_Core_PseudoConstant::getKey('CRM_Core_BAO_Phone', 'phone_type_id', 'Phone');
    $config->setOptions($options);
    $config->store();
    $config->cloneProfile('engagement');
    $config->cloneProfile('DD');
    $config->store();

    $creditor = civicrm_api3('SepaCreditor', 'create', [
      'creditor_type' => 'SEPA',
      'currency' => 'EUR',
      'mandate_active' => 1,
      'iban' => self::CREDITOR_IBAN,
      'uses_bic' => FALSE,
    ]);
    \CRM_Sepa_Logic_Settings::setSetting($creditor['id'], 'batching_default_creditor');
  }

  private static function createOptionGroup(string $name, array $values): void {
    if (!OptionGroup::get(FALSE)->addWhere('name', '=', $name)->execute()->count()) {
      OptionGroup::create(FALSE)
        ->addValue('name', $name)
        ->addValue('title', $name)
        ->execute();
    }
    foreach ($values as $label => $value) {
      self::createOptionValue($name, $label, $label, $value);
    }
  }

  private static function createOptionValue(string $group, string $name, string $label, ?string $value = NULL): void {
    $exists = OptionValue::get(FALSE)
      ->addWhere('option_group_id:name', '=', $group)
      ->addWhere('name', '=', $name)
      ->execute()
      ->count();
    if (!$exists) {
      $create = OptionValue::create(FALSE)
        ->addValue('option_group_id:name', $group)
        ->addValue('name', $name)
        ->addValue('label', $label);
      if ($value !== NULL) {
        $create->addValue('value', $value);
      }
      $create->execute();
    }
  }

  private static function createCustomGroup(string $name, string $extends, ?array $extendsValues, array $fields): void {
    if (!CustomGroup::get(FALSE)->addWhere('name', '=', $name)->execute()->count()) {
      $group = CustomGroup::create(FALSE)
        ->addValue('name', $name)
        ->addValue('title', $name)
        ->addValue('extends', $extends)
        ->addValue('table_name', 'civicrm_value_' . $name);
      if ($extendsValues) {
        $group->addValue('extends_entity_column_value:name', $extendsValues);
      }
      $group->execute();
    }
    foreach ($fields as $fieldName => $values) {
      $exists = CustomField::get(FALSE)
        ->addWhere('custom_group_id:name', '=', $name)
        ->addWhere('name', '=', $fieldName)
        ->execute()
        ->count();
      if (!$exists) {
        CustomField::create(FALSE)
          ->setValues($values + ['custom_group_id:name' => $name, 'name' => $fieldName, 'label' => $fieldName, 'column_name' => $fieldName])
          ->execute();
      }
    }
  }

  public function setUp(): void {
    parent::setUp();
    $this->resetStatics();
    $this->uploadedFiles = $this->listUploadedFiles();
    $this->api = new CRM_Donutapp_Test_FakeFormunautsApi();
    $this->api->install();
    $this->apiCalls = [];
    $this->apiCallRecorder = function ($event) {
      $request = $event->getApiRequest();
      if (is_array($request) && ($request['version'] ?? NULL) == 3) {
        $this->apiCalls[] = [$request['entity'], $request['action'], $request['params']];
      }
    };
    // before core's APIv3SchemaAdapter adds the spec defaults
    \Civi::dispatcher()->addListener('civi.api.prepare', $this->apiCallRecorder, \Civi\API\Events::W_EARLY);

    $this->userContactId = $this->createContact('User');
    \CRM_Core_Session::singleton()->set('userID', $this->userContactId);

    $this->ddCampaignId = $this->createCampaign('DD', 'Direct Dialog', 'DD');
    $this->defaultCampaignId = $this->createCampaign('DD_2026', 'Direct Dialog 2026');
    foreach (['Community NL', 'Donation Info'] as $title) {
      Group::create(FALSE)
        ->addValue('title', $title)
        ->addValue('name', str_replace(' ', '_', $title))
        ->execute();
    }
    // production settings, as stored
    \Civi::settings()->set('donutapp_campaign_map', []);
    \Civi::settings()->set('donutapp_order_type_map', ['default' => 'T-Shirt: Planet Whale']);
    \Civi::settings()->set('donutapp_membership_type_map', ['Förder:in' => 'Förderer']);
    \Civi::settings()->set('donutapp_sync_fundraiser_contact_details', '0');
    \Civi::settings()->set('donutapp_workshift_customer_filter', ['158']);
    \Civi::settings()->set('donutapp_topic_campaign_map', []);

    $this->dialogerId = $this->createDialoger('1337', 'Benjen', 'Stark');
  }

  public function tearDown(): void {
    \Civi::dispatcher()->removeListener('civi.api.prepare', $this->apiCallRecorder);
    \CRM_Core_Session::singleton()->set('userID', NULL);
    \CRM_Core_Config::singleton()->userPermissionClass->permissions = NULL;
    $this->resetStatics();
    // the importers store PDFs; the rollback doesn't remove them
    foreach (array_diff($this->listUploadedFiles(), $this->uploadedFiles) as $file) {
      unlink($file);
    }
    parent::tearDown();
  }

  private function listUploadedFiles(): array {
    return glob(\CRM_Core_Config::singleton()->customFileUploadDir . '*.pdf') ?: [];
  }

  /**
   * The API client and the workshift sync keep state in static properties.
   */
  private function resetStatics(): void {
    CRM_Donutapp_API_Client::$apiEndpoint = CRM_Donutapp_API_Client::API_ENDPOINT;
    CRM_Donutapp_API_Client::$oauth2Endpoint = CRM_Donutapp_API_Client::OAUTH2_ENDPOINT;
    CRM_Donutapp_API_Client::$clientId = NULL;
    CRM_Donutapp_API_Client::$clientSecret = NULL;
    CRM_Donutapp_API_Client::$accessToken = NULL;
    CRM_Donutapp_API_Client::$userAgent = NULL;
    CRM_Donutapp_API_Client::$client = NULL;
    CRM_Donutapp_API_Client::$oauth2Client = NULL;
    \Closure::bind(function () {
      self::$_fundraisers = NULL;
      self::$_workshifts = NULL;
    }, NULL, CRM_Donutapp_API_Workshift::class)();
  }

  protected function createContact(string $lastName, array $values = []): int {
    return Contact::create(FALSE)
      ->setValues($values + [
        'contact_type' => 'Individual',
        'first_name' => 'Test',
        'last_name' => $lastName,
      ])
      ->execute()
      ->single()['id'];
  }

  protected function createDialoger(string $dialogerId, string $firstName, string $lastName, array $values = []): int {
    return $this->createContact($lastName, $values + [
      'contact_sub_type' => ['Dialoger'],
      'first_name' => $firstName,
      'dialoger_data.dialoger_id' => $dialogerId,
    ]);
  }

  protected function createCampaign(string $name, string $title, ?string $externalIdentifier = NULL): int {
    return Campaign::create(FALSE)
      ->addValue('name', $name)
      ->addValue('title', $title)
      ->addValue('external_identifier', $externalIdentifier)
      ->execute()
      ->single()['id'];
  }

  protected function createGroup(string $title): int {
    return Group::create(FALSE)
      ->addValue('title', $title)
      ->execute()
      ->single()['id'];
  }

  protected function createMembershipType(string $name): int {
    return MembershipType::create(FALSE)
      ->addValue('name', $name)
      ->addValue('member_of_contact_id', 1)
      ->addValue('financial_type_id:name', 'Member Dues')
      ->addValue('duration_unit', 'lifetime')
      ->addValue('duration_interval', 1)
      ->addValue('period_type', 'rolling')
      ->execute()
      ->single()['id'];
  }

  protected function nextUid(): int {
    return $this->nextUid++;
  }

  /**
   * Fields the importers read from DonutApp records, shared by petitions and
   * donations.
   */
  private function donorRecord(int $uid, string $endpoint): array {
    return [
      'uid' => $uid,
      'person_id' => 'GT' . $uid,
      'createtime' => '2019-10-29T16:30:24.227000Z',
      'uploadtime' => '2019-10-29T16:35:25.535888Z',
      'on_hold' => FALSE,
      'status' => 'none',
      'campaign_id' => 260,
      'customer_id' => 158,
      'fundraiser_code' => 'gpat-1337',
      'fundraiser_name' => 'Stark, Benjen',
      'welcome_email_status' => 'sent',
      'donor_salutation' => 2,
      'donor_sex' => 2,
      'donor_academic_title' => NULL,
      'donor_first_name' => 'Jon',
      'donor_last_name' => 'Snow',
      'donor_date_of_birth' => '1961-11-14',
      'donor_email' => 'snow@thewatch.example.org',
      'donor_mobile' => '+43664123456',
      'donor_phone' => NULL,
      'donor_street' => 'Main Street',
      'donor_house_number' => '1',
      'donor_zip_code' => '1234',
      'donor_city' => 'Castle Black',
      'donor_country' => 'AT',
      'newsletter_optin' => NULL,
      'special1' => '',
      'special2' => '',
      'pdf' => CRM_Donutapp_Test_FakeFormunautsApi::API_BASE . $endpoint . '/pdf/?uid=' . $uid,
    ];
  }

  protected function donation(array $values = []): array {
    $uid = $values['uid'] ?? $this->nextUid();
    return $values + $this->donorRecord($uid, 'donations') + [
      'payment_method' => 'donut-sepa',
      'membership_channel' => 'Kontaktart:F2F',
      'membership_type' => 'Förder:in',
      'donation_amount_annual' => '180,00',
      'direct_debit_interval' => 12,
      'contract_start_date' => '2019-10-26',
      'bank_account_iban' => 'AT61 1904 3002 3457 3201',
      'bank_account_bic' => '',
      'bank_account_holder' => 'Jon Snow',
      'interest_group' => NULL,
      'topic_group' => NULL,
      'shirt_type' => '',
      'shirt_size' => '',
      'external_campaign_id' => NULL,
    ];
  }

  protected function petition(array $values = []): array {
    $uid = $values['uid'] ?? $this->nextUid();
    return $values + $this->donorRecord($uid, 'petitions') + [
      'petition_id' => '14',
      'external_campaign_id' => NULL,
    ];
  }

  /**
   * Activities of a type with a target contact, oldest first.
   */
  protected function getActivities(string $type, int $targetContactId): array {
    return (array) Activity::get(FALSE)
      ->addSelect('*', 'source_contact_id', 'status_id:name', 'medium_id:name',
        'engagement_campaign.engagement_campaign', 'petition_information.petition_dialoger')
      ->addWhere('activity_type_id:name', '=', $type)
      ->addWhere('target_contact_id', 'CONTAINS', $targetContactId)
      ->addOrderBy('id')
      ->execute();
  }

  /**
   * Titles of the groups a contact was added to, sorted.
   */
  protected function getGroupTitles(int $contactId): array {
    $titles = GroupContact::get(FALSE)
      ->addSelect('group_id:label')
      ->addWhere('contact_id', '=', $contactId)
      ->addWhere('status', '=', 'Added')
      ->execute()
      ->column('group_id:label');
    sort($titles);
    return $titles;
  }

  /**
   * Run an import API the way the scheduled job does.
   */
  protected function runImport(string $entity, array $params = []): array {
    return civicrm_api3($entity, 'import', $params + [
      'client_id' => self::CLIENT_ID,
      'client_secret' => self::CLIENT_SECRET,
      'campaign_id' => (string) $this->defaultCampaignId,
    ]);
  }

  /**
   * Make the next API3 call to an entity and action throw a PHP error.
   */
  protected function failNextApiCall(string $entity, string $action, \Throwable $error): void {
    $listener = function ($event) use ($entity, $action, $error, &$listener) {
      $request = $event->getApiRequest();
      if (is_array($request) && ($request['version'] ?? NULL) == 3
        && strtolower($request['entity']) === strtolower($entity)
        && strtolower($request['action']) === strtolower($action)) {
        \Civi::dispatcher()->removeListener('civi.api.prepare', $listener);
        throw $error;
      }
    };
    \Civi::dispatcher()->addListener('civi.api.prepare', $listener, \Civi\API\Events::W_EARLY);
  }

  /**
   * Assert that $callback leaves the transaction state as it found it: no
   * transaction left open, none closed.
   */
  protected function assertTransactionUnchanged(callable $callback): void {
    $manager = \Civi\Core\Transaction\Manager::singleton();
    $refCount = function ($frame) {
      return $frame ? \Closure::bind(function () {
        return $this->refCount;
      }, $frame, $frame)() : NULL;
    };
    $frame = $manager->getFrame();
    $count = $refCount($frame);
    $callback();
    $this->assertSame($frame, $manager->getFrame());
    $this->assertSame($count, $refCount($manager->getFrame()));
  }

  /**
   * Parameters of the recorded API3 calls to an entity and action.
   */
  protected function getApiCallParams(string $entity, string $action): array {
    $params = [];
    foreach ($this->apiCalls as [$callEntity, $callAction, $callParams]) {
      if (strtolower($callEntity) === strtolower($entity) && strtolower($callAction) === strtolower($action)) {
        unset($callParams['version'], $callParams['check_permissions']);
        $params[] = $callParams;
      }
    }
    return $params;
  }

  /**
   * Import error activities, oldest first.
   */
  protected function getImportErrors(): array {
    return (array) Activity::get(FALSE)
      ->addSelect('subject', 'details', 'status_id:name')
      ->addWhere('activity_type_id:name', '=', 'streetimport_error')
      ->addOrderBy('id')
      ->execute();
  }

  /**
   * Error messages of the import error activities (the first <pre> block of
   * their details), oldest first.
   */
  protected function getImportErrorMessages(): array {
    return array_map(function (array $activity) {
      preg_match('#<pre>(.*?)</pre>#s', $activity['details'], $match);
      return trim($match[1] ?? $activity['details']);
    }, $this->getImportErrors());
  }

  protected function assertNoImportErrors(): void {
    $this->assertSame([], $this->getImportErrorMessages());
  }

  protected function findContactByEmail(string $email): array {
    return Contact::get(FALSE)
      ->addWhere('email_primary.email', '=', $email)
      ->execute()
      ->single();
  }

  /**
   * Raw row of a custom group's table, as SQL consumers see it.
   *
   * Read through JSON_OBJECT(): the DAO returns some NULL values as ''.
   */
  protected function getCustomRow(string $customGroup, int $entityId): array {
    $table = CustomGroup::get(FALSE)
      ->addWhere('name', '=', $customGroup)
      ->execute()
      ->single()['table_name'];
    $columns = \CRM_Core_DAO::executeQuery("SHOW COLUMNS FROM `$table`")->fetchMap('Field', 'Field');
    unset($columns['id']);
    $pairs = [];
    foreach ($columns as $column) {
      $pairs[] = "'$column', `$column`";
    }
    $rows = \CRM_Core_DAO::executeQuery('SELECT JSON_OBJECT(' . implode(', ', $pairs) . ") AS json FROM `$table` WHERE entity_id = %1", [
      1 => [$entityId, 'Integer'],
    ])->fetchAll();
    $this->assertCount(1, $rows, "Expected one row in $table for entity $entityId");
    return json_decode($rows[0]['json'], TRUE);
  }

}
