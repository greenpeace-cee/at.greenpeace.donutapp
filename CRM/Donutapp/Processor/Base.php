<?php

abstract class CRM_Donutapp_Processor_Base {
  protected $params;

  /**
   * Use this function do verify whether the setup works for this processor
   *
   * If something's wrong, throw an exception
   *
   * @throws Exception
   *  if anything's wrong
   */
  abstract public function verifySetup();

  public function __construct($params) {
    $this->params = $params;
  }

  /**
   * Process entity
   *
   * @return mixed
   */
  abstract public function process();

  /**
   * Verify that the given extension is active
   *
   * @param string $extension_key
   *   the key of the extension, e.g. de.systopia.xcm
   *
   * @throws CRM_Donutapp_Processor_Exception
   *   if the extension is not installed/active
   */
  public function assertExtensionInstalled($extension_key) {
    if (!isset(\Civi::$statics[__CLASS__]['activeExtensions'])) {
      $query = civicrm_api3('Extension', 'get', [
        'is_active'    => 1,
        'option.limit' => 0,
        'return'       => 'key',
      ]);
      \Civi::$statics[__CLASS__]['activeExtensions'] = array_column($query['values'], 'key');
    }

    if (!in_array($extension_key, \Civi::$statics[__CLASS__]['activeExtensions'])) {
      throw new CRM_Donutapp_Processor_Exception("Required extension '{$extension_key}' not active/installed.");
    }
  }

  /**
   * Log the given entity data to a log file
   *
   * @param CRM_Donutapp_API_Entity $entity
   *   the entity to log
   *
   * @param string $id_field
   *   field from which to take the ID
   */
  public function logEntity($entity, $id_field = 'uid') {
    static $log_folder = null;
    if ($log_folder === null) {
      $config = CRM_Core_Config::singleton();
      $log_folder = $config->configAndLogDir . DIRECTORY_SEPARATOR . 'DonutAppLogs';
      if (!file_exists($log_folder)) {
        mkdir($log_folder);
      }
    }

    // build file name
    $file_name = date('Y-m-d_H:i:s') . '_' . get_class($entity) . '_' . $entity->$id_field . '.log';
    $file_path = $log_folder . DIRECTORY_SEPARATOR . $file_name;
    file_put_contents($file_path, json_encode($entity->getData(), JSON_PRETTY_PRINT));
  }
}
