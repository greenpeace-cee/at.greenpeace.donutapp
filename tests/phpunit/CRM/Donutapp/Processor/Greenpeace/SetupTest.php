<?php

/**
 * The import APIs check that the extensions they call into are active.
 *
 * @group headless
 */
class CRM_Donutapp_Processor_Greenpeace_SetupTest extends CRM_Donutapp_Test_DonutappTestCase {

  /**
   * @dataProvider missingExtensionProvider
   */
  public function testMissingExtension(string $apiEntity, string $extension, bool $required): void {
    $hideExtension = function ($event) use ($extension) {
      $request = $event->getApiRequest();
      if ($request instanceof \Civi\Api4\Generic\AbstractAction
        && $request->getEntityName() === 'Extension' && $request->getActionName() === 'get') {
        $result = $event->getResponse();
        $result->exchangeArray(array_values(array_filter((array) $result, function ($record) use ($extension) {
          return $record['key'] !== $extension;
        })));
      }
    };
    \Civi::dispatcher()->addListener('civi.api.respond', $hideExtension);

    try {
      $this->runImport($apiEntity);
      $error = NULL;
    }
    catch (CRM_Core_Exception $e) {
      $error = $e->getMessage();
    }
    finally {
      \Civi::dispatcher()->removeListener('civi.api.respond', $hideExtension);
    }

    $this->assertSame($required ? "Required extension '$extension' not active/installed." : NULL, $error);
  }

  public static function missingExtensionProvider(): array {
    $cases = [];
    $shared = ['de.systopia.xcm', 'de.systopia.identitytracker', 'be.aivl.streetimport', 'com.cividesk.normalize'];
    foreach ($shared as $extension) {
      $cases["petition: $extension"] = ['DonutPetition', $extension, TRUE];
      $cases["donation: $extension"] = ['DonutDonation', $extension, TRUE];
    }
    $cases['petition: at.greenpeace.gpapi'] = ['DonutPetition', 'at.greenpeace.gpapi', TRUE];
    foreach (['de.systopia.contract', 'org.project60.sepa', 'greenpeace_contribute'] as $extension) {
      $cases["petition: $extension"] = ['DonutPetition', $extension, FALSE];
      $cases["donation: $extension"] = ['DonutDonation', $extension, TRUE];
    }
    $cases['donation: at.greenpeace.gpapi'] = ['DonutDonation', 'at.greenpeace.gpapi', FALSE];
    return $cases;
  }

}
