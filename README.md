<!--
  - SPDX-FileCopyrightText: 2017-2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-FileCopyrightText: 2015-2017 ownCloud GmbH
  - SPDX-License-Identifier: AGPL-3.0-only AND (AGPL-3.0-or-later OR AGPL-3.0-only)
-->
# 👥 Guests

[![REUSE status](https://api.reuse.software/badge/github.com/nextcloud/guests)](https://api.reuse.software/info/github.com/nextcloud/guests)

The Nextcloud Guests app allows you to create users which can only see files shared with them and access a customizable set of apps.

![image](https://github.com/nextcloud/guests/assets/1731941/e1d1f71d-458f-48c1-a837-b3c9d6d03ac3)

Guests accounts can be created from the share menu by entering either the recipients email or name and choosing *Invite guest*. Once the
share is created the guest user will receive an email notification about the mail with a link to set their password.

Guest users can only access files shared with them and cannot create any files outside of shares. Additionally, the apps accessible to guest
accounts are limited to an allowlist.

## Installation

The app is published in the [app store](https://apps.nextcloud.com/apps/guests). It can be [installed through Nextcloud's app management UI](https://docs.nextcloud.com/server/latest/admin_manual/apps_management.html#managing-apps).

## Development

Development is ongoing. A [CHANGELOG](https://github.com/nextcloud/guests/blob/main/CHANGELOG.md) covers the highlights. [New releases are also published](https://github.com/nextcloud-releases/guests/releases) on GitHub.

## Usage

Guests are be created via the Web UI or `occ guests` commands. The admin can also customize system-wide guest related behavior by going to *Administration settings->Guests* in the Web UI.

### Creating a guest

1. Create a guest user by typing their email address into the sharing dialog
2. Select *Invite guest* in the menu that appears.

The guest will receive an email invitation with a link to create an account. They only have access to files which are shared with them.

Optionally, when creating a guest the following values may also be specified:

* Set a display name for the guest user.
* Set a language for the invitation email (otherwise the server's [default language](https://docs.nextcloud.com/server/latest/admin_manual/configuration_server/config_sample_php_parameters.html#user-experience) will be used).

Admins/Group admins also may:

* specify the group(s) to put the guest user in (see [Guest specific behavior and configuration](https://github.com/nextcloud/guests/blob/main/README.md#guest-specific-behavior-and-configuration) for details).

![image](https://github.com/nextcloud/guests/assets/1731941/68edbd4f-fedc-45f0-8241-2e1cd12d04de)

> [!WARNING]
> While it is easy to create a new Guest, it's important to understand the default behavior and how guests interact with other features in Nextcloud. See [Guest specific behavior and configuration](https://github.com/nextcloud/guests/blob/main/README.md#guest-specific-behavior-and-configuration) for details.

### Deleting a guest

Guests may be deleted in the same way you would remove (or disable) regular user accounts. Guests are in the group *Guests*.

### `occ` commands

The command `occ guests:add` can be used to create guest users on the command-line.

```
php occ guests:add [--uid [UID]] [--generate-password] [--password-from-env] [--display-name [DISPLAY-NAME]] [--language [LANGUAGE]] [--] <created-by> <email>
```

For example:

```bash
OC_PASS=somepassword php occ guests:add --password-from-env --display-name "Max Mustermann" --language "de_DE" admin maxmustermann@example.com
```

The user will then be able to login with "maxmustermann@example.com" using the given password.

By default the guest's login name (user ID) is derived from the email address, or a hash of it when the *"Use a hash of the email as user ID for improved privacy"* setting is enabled. To give the guest a free-form login name instead, pass `--uid`:

```bash
OC_PASS=somepassword php occ guests:add --password-from-env --uid maxm admin maxmustermann@example.com
```

The guest can then log in with "maxm".

When using `--generate-password` instead of giving a password, a random password will be generated. The guest user should then use the "forgot password" link to reset it.

> [!NOTE]
> The `occ` command will only create the guest account (i.e. it will not send out the invite email).

#### List existing guest users

The following command will list existing guest users:
```bash
% php occ guests:list
+---------------------------+----------------+------------+---+
| Email                     | Name           | Invited By |   |
+---------------------------+----------------+------------+---+
| maxmustermann@example.com | Max Mustermann | admin      | 0 |
+---------------------------+----------------+------------+---+
```

## Guest Specific Behavior and Configuration

Guest users interact with sharing and security functionality in unique ways. Many of the default behaviors related to Guests can also be customized.

> [!TIP]
> It's important to understand how the Guests app interacts with other aspects of Nextcloud even if you choose to utilize the default settings.

### Inviting guests (sharing)

It is possible to restrict users to only share within the groups they are members of themselves (_Settings > Administration > Sharing > ```Restrict users to only share with users in their groups```_)

If that setting is turned on, guests can only be invited by [group admins](https://docs.nextcloud.com/server/latest/admin_manual/configuration_user/user_configuration.html).

Upon invitation, the group admin must select at least one of their adminstrated groups the guest shall be member of.

### Share acceptance

Guest users automatically accept all files and folders that are shared with them. This is in contrast to regular full users (who have to actively accept incoming shares since Nextcloud 18).

### Restricting app access

Administrators can set an allowlist of apps that guest users have access to.

By default the following are allowed:

* `files_trashbin`
* `files_versions`
* `files_sharing`
* `files_texteditor`
* `text`
* `activity`
* `firstrunwizard`
* `photos`
* `notifications`
* `dashboard`
* `user_status`
* `weather_status`

In addition, the following apps are always allowed to ensure minimal functionality:

* core
* `theming`
* `settings`
* `avatar`
* `files`
* `heartbeat`
* `dav`
* `guests`
* `impersonate`
* `accessibility`
* `terms_of_service`
* `dashboard`
* `weather_status`
* `user_status`
* `apporder`
* `twofactor_totp`
* `twofactor_webauthn`
* `twofactor_backupcodes`
* `twofactor_nextcloud_notification`
* `twofactor_gateway`
* `intrusion_detection`

Two-factor authentication has to keep working for guests as well, otherwise an instance that enforces it locks them out. So any enabled app that declares a two-factor provider in its `appinfo/info.xml` is allowed too, even when it is not on the list above and the administrator did not add it to the allowlist. Such an app is still offered in the allowlist picker, but ticking or unticking it there makes no difference. Apps that register their provider from the app bootstrap instead cannot be recognised that way, which is why `twofactor_backupcodes` and `twofactor_gateway` are listed by name.

The same goes for `intrusion_detection`: when it asks a guest to confirm a suspicious login, for example with a code sent by email, the guest has to reach its confirmation pages to finish the login.

### Hide other users

By default, guests will not be able to list other users in the system, but if a guest gets added to a group they will be able
to list users within that group (and, for example, share files with those users).

As a result, guests will be able to see each other as they are part of the same `guest` group. To prevent that behavior, you can add the `guest` group to the "Exclude groups from sharing" settings. You can find more information in [our documentation about sharing](https://docs.nextcloud.com/server/21/admin_manual/configuration_files/file_sharing_configuration.html).

### Default quota for new guests

New guest accounts are created with a default storage quota. This default comes from the **Quick presets** configuration (*Administration → Quick presets*), where it is listed as *"set default disk quota assigned to guest account at its creation"* (`guest_quota`). Its value depends on the selected preset: the **Default** preset uses `0 B`, while organization or family presets use a non-zero quota such as `1 GB` or `10 GB`. As a result, on many instances guests no longer receive `0 B` automatically.

Administrators can review and override this default under **Administration settings → Guests → "Default quota for new guest accounts"**: pick a preset (the *Default* entry shows the current preset value), *Unlimited*, or enter a custom size such as `500 MB`.

It can also be set on the command line:

```
occ config:app:set guests guest_quota --value "500 MB"
```

Remove the override to fall back to the Quick presets default again:

```
occ config:app:delete guests guest_quota
```

### Converting accounts to guests

An administrator can convert a regular account into a guest account. In *Administration settings → Users*, open the account's `…` menu and choose **Convert to guest account**. The account keeps its login name and password but becomes a limited guest, restricted to the apps allowed for guests, and receives the [default guest quota](#default-quota-for-new-guests). The conversion cannot be undone automatically.

This is only possible for accounts that

* use the database backend,
* are not already a guest, and
* have **never logged in**.

A typical use case is self-registration through the [registration](https://apps.nextcloud.com/apps/registration) app with *"Require administrator approval"* enabled: those accounts are created disabled and never logged in, so instead of enabling them an administrator can downgrade them to guests. Once such an account has logged in, conversion is no longer possible.

If you would rather registered users keep their email address as login name, enable *"Force email as login name"* in the registration app settings.

### Converting guest users to full users

Guest users can be automatically converted into full users (provided by any other user back end like SAML, LDAP, OAuth, database...) on their **first** login. When this happens they will retain their shares.

For this to happen the following must be true:

* The target (new) account needs to have the same email address as the guest account.
* The `config.php` setting `'migrate_guest_user_data' => true,` must be added.

By default the old (guest) account will be disabled after successful conversion. The `config.php` setting `'remove_guest_account_on_conversion' => true` can be set if you want the old account to be deleted rather than disabled.

## Audit log

When the admin_audit app is enabled, Guests writes these entries to the audit log:

| Operation | Logged when |
| --- | --- |
| `guests.user.converted_to_guest` | A regular account was converted to a guest account |
| `guests.transfer.requested` | A transfer of a guest account to a regular account was requested |
| `guests.guest_data.transferred` | The files and incoming shares of a guest were transferred to a regular account |
| `guests.settings.updated` | The guest settings were saved |
| `guests.app_whitelist.reset` | The guest app allowlist was reset to the default |

## Help & Contributing

- Bug reports: https://github.com/nextcloud/guests/issues (*not* for general troubleshooting assistance)
- Enhancement ideas: https://github.com/nextcloud/guests/issues
- Pull requests: https://github.com/nextcloud/guests/pulls
- Troubleshooting assistance: https://help.nextcloud.com
- Code: https://github.com/nextcloud/guests/tree/main
