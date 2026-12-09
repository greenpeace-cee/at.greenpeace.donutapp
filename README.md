# CiviCRM DonutApp Integration

[![Run unit tests](https://github.com/greenpeace-cee/at.greenpeace.donutapp/actions/workflows/unit-tests.yml/badge.svg)](https://github.com/greenpeace-cee/at.greenpeace.donutapp/actions/workflows/unit-tests.yml)

This extension connects CiviCRM with [DonutApp](https://donutapp.io/app/) by [Formunauts](https://www.formunauts.at/en/).

The extension is licensed under [AGPL-3.0](LICENSE.txt).

## Requirements

* PHP 8.5+
* CiviCRM 6.21+ with CiviCampaign
* Extensions:
  * both imports: Extended Contact Matcher (`de.systopia.xcm`), Contact Identity
    Tracker (`de.systopia.identitytracker`), Bulk Importer
    (`be.aivl.streetimport`), Cividesk Normalize (`com.cividesk.normalize`)
  * petitions: GP API (`at.greenpeace.gpapi`)
  * donations: Contracts (`de.systopia.contract`), CiviSEPA
    (`org.project60.sepa`), Greenpeace Contribute (`greenpeace_contribute`),
    Webshop Tools (`webshoptools`) for webshop orders
* Site configuration the imports write to:
  * contact subtype `Dialoger` with the custom group `dialoger_data`
  * activity types `Online_Mailing`, `Bounce` and `Webshop Order`, with the
    custom groups `email_information`, `bounce_information`,
    `activity_hierarchy` and `webshop_information`
  * options by name: `Formunauts` (`email_provider`), `Transactional`
    (`mailing_type`), `Hardbounce` and `Softbounce` (`bounce_type`)
  * the XCM profile `DD`, a campaign with the external identifier `DD`, the
    group titled `Community NL` and the groups titled like DonutApp's interest
    and topic groups

## Installation

The extension brings its own copy of Guzzle. After cloning or downloading it,
install it with [Composer](https://getcomposer.org/):

```bash
git clone https://github.com/greenpeace-cee/at.greenpeace.donutapp.git
composer install --working-dir=at.greenpeace.donutapp --no-dev
cv en donutapp
```

## Usage

To use the DonutApp API, you need `client_id` and `client_secret`, which will
be provided by Formunauts. The API calls run as a CiviCRM user, e.g.
`cv api --user=<name>`, because the activities they create need a source
contact.

* `DonutPetition.import` imports petitions.
* `DonutDonation.import` imports donations: contracts with a recurring SEPA
  mandate, or one-off SEPA donations.
* `FormunautsWorkshift.sync` imports the work shifts of fundraisers and deletes
  the ones Formunauts no longer lists. Use `offset_date` to skip shifts before
  a date.
* `DonutPetition.confirm` and `DonutDonation.confirm` confirm the retrieval of
  a single record.

Imports skip records that are on hold, and wait up to an hour for the status of
a welcome email that is still being sent. A record that fails is recorded as an
import error activity and is not confirmed.

Campaigns used when creating entities can be specified through various means
and are used in this precedence:

* Via an optional/custom `external_campaign_id` field within the DonutApp
  API response
* Via the `donutapp_campaign_map` setting, which maps DonutApp campaigns
  to CiviCRM campaigns. The mapping is stored as an array in the form of
  `['{donutapp_campaign_id}' => '{civicrm_campaign_id}']`.
* Via the `campaign_id` parameter passed to the `import` API

Webshop Order Types used when processing donations can be specified either by:

* Using the `donutapp_order_type_map` setting, which maps DonutApp membership
  types to order types (value, name or label of the option). Example:
  `{"Special_Membership_Type":"Special_Order_Type","default":"Fallback Order Type"}`
* Using a `order_type` field in the Donation payload, e.g. if the order type
  selection should be part of the donation form

Other settings:

* `donutapp_membership_type_map`: maps DonutApp membership types to the names
  of CiviCRM membership types
* `donutapp_topic_campaign_map`: maps topic groups to the names of engagement
  campaigns
* `donutapp_workshift_customer_filter`: only import work shifts of these
  Formunauts customer IDs (the sync deletes stored shifts of other customers)
* `donutapp_sync_fundraiser_contact_details`: add address, email and phone to
  fundraisers created by the work shift sync

The work shifts are stored in the custom group `fundraiser_workshift` (table
`civicrm_value_fundraiser_workshift`), which extends dialogers.

## Development

Run the tests in a buildkit environment:

```bash
CIVICRM_UF=UnitTests phpunit9
```
