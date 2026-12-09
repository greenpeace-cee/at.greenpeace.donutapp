<?php

require_once 'donutapp.civix.php';
$autoload = __DIR__ . '/vendor/autoload.php';

if (file_exists($autoload)) {
  require_once $autoload;
}


/**
 * Implements hook_civicrm_config().
 *
 * @link http://wiki.civicrm.org/confluence/display/CRMDOC/hook_civicrm_config
 */
function donutapp_civicrm_config(&$config) {
  _donutapp_civix_civicrm_config($config);
}

/**
 * Implements hook_civicrm_install().
 *
 * @link http://wiki.civicrm.org/confluence/display/CRMDOC/hook_civicrm_install
 */
function donutapp_civicrm_install() {
  _donutapp_civix_civicrm_install();
}

/**
 * Implements hook_civicrm_enable().
 *
 * @link http://wiki.civicrm.org/confluence/display/CRMDOC/hook_civicrm_enable
 */
function donutapp_civicrm_enable() {
  _donutapp_civix_civicrm_enable();
}
