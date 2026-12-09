=== Sendrail SMS Login ===
Contributors: sendrail
Tags: two-factor, 2fa, sms, login, security
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Two-factor login for WordPress with a code sent by SMS through Sendrail. Codes go to mobile numbers in 41 European countries.

== Description ==

Sendrail SMS Login adds a second step to the WordPress login. After the password, the user gets a code by SMS and types it to get in. A stolen or guessed password is then not enough.

Codes are sent through [Sendrail](https://sendrail.cz) (website in Czech), a Czech SMS API with prepaid credit and no monthly fee. The plugin works on any WordPress site; WooCommerce is not needed, but when it is active, customers find the setting in their account too.

**Mobile numbers in 41 European countries.** Sendrail sends codes to the Czech Republic, Slovakia and other countries in Europe, 41 in all; the [price list](https://sendrail.cz/cenik) (in Czech) lists them. Each API key also has its own list of allowed countries, which you can change in the key settings in the Sendrail dashboard. A number typed without an international prefix is taken as Czech. A user whose number is in a country Sendrail does not send to, or that the key does not allow, cannot switch SMS login on; if their role must use it, an administrator can exempt that user.

**What it does**

* A code by SMS after the password, on the standard login screen and on any login form that uses the WordPress login (for example the WooCommerce "My account" form).
* Each user switches it on in their profile and confirms the mobile number with a code first, so nobody locks themselves out with a mistyped number.
* Ten backup codes for the day the phone is not at hand. Each works once; new ones can be made at any time.
* "Do not ask on this device" for a number of days you choose, or never. Changing the password forgets the remembered devices.
* Roles that may switch it on and roles that must use it. Until a user whose role must use it has set it up, the account can only read pages and set it up: the administration, REST API, XML-RPC, application passwords and shop forms are closed to it.
* An administrator can switch it off for a user who lost the phone, and exempt a single user from the duty.
* The Users screen shows who has it switched on.
* XML-RPC stops accepting the account password of protected users.
* A shortcode `[sendrail_login]` puts the setting on any page for logged-in users.
* The API key is checked with Sendrail when it is saved, and never shown again in the page.
* A warning in the administration when codes cannot be sent, for example because the credit ran out, with the reason in plain words.
* Emergency switch in `wp-config.php` and a WP-CLI command.
* Personal data export and erasure (Tools → Export / Erase Personal Data) and a suggested text for the privacy policy.
* English and Czech.

**What you need**

* A Sendrail account and an API key. The Sendrail website, dashboard, price list, terms and privacy policy are in Czech; only the [API documentation](https://sendrail.cz/docs) is in English.
* Credit. Every code is one SMS, charged from prepaid credit in Czech crowns (CZK), without VAT; see the [price list](https://sendrail.cz/cenik) (in Czech). Established customers can arrange monthly invoicing instead of prepaid credit.
* To try it: a new account gets 100 free messages after verifying its phone number. Until the first top-up they can be sent only to that verified number. A test key sends nothing and costs nothing (see the FAQ).

**Sender**

Codes are sent from Sendrail's shared mobile numbers (Czech; abroad they may be Slovak) through Sendrail's own gateways. A custom sender name (alphanumeric sender ID) is not available. The name of your site is put in front of the text of the SMS.

**What it does not do**

It does not replace the password and offers no other second factor (authenticator app, e-mail, security key).

Application passwords skip the second step by design: they are meant for programs (REST API, XML-RPC), which cannot type a code. Guard them like passwords and revoke those you do not need. A user whose role must use SMS login cannot create or use application passwords until they have set SMS login up.

== External services ==

This plugin connects to the Sendrail API (`https://api.sendrail.cz`) to send verification codes by SMS and to check them. It is the purpose of the plugin and nothing works without it. Sendrail is operated by Martin Myška, Czech business ID (IČO) 07705581, Czech Republic.

Data is sent only after you have saved an API key in the settings, in these situations:

* **When a user confirms a mobile number in the profile and when a user with SMS login logs in**: the user's phone number, the language of the user's profile (it picks the language of the SMS text) and the name of the site without diacritics, shortened to 20 characters, which is put in front of the text. Sendrail makes the code, sends it and keeps only its hash. Your API key is sent for authentication.
* **When the user types the code**: the typed code and the identifier of the verification, to learn whether the code is right.
* **When you save a new API key and when you press "Test connection"** in the settings: only the API key, to check it and read the credit of your account.

The plugin does not collect any usage statistics and does not contact any other server.

* [Sendrail terms of service](https://sendrail.cz/podminky) (in Czech)
* [Sendrail privacy policy](https://sendrail.cz/soukromi) (in Czech)
* [API documentation](https://sendrail.cz/docs) (in English)

== Installation ==

1. Install and activate the plugin.
2. Create an account at [sendrail.cz](https://sendrail.cz) and create an API key in the dashboard (the dashboard is in Czech).
3. Go to Settings → Sendrail SMS Login, paste the API key and save. Press "Test connection" to see your credit.
4. Open your profile (Users → Profile), find "SMS login", type your mobile number, press "Send the code" and confirm it with the code from the SMS.
5. Write down the backup codes that appear. They are shown only once.
6. Optional: in the settings choose the roles that must use SMS login.

== Frequently Asked Questions ==

= Is the plugin free? =

The plugin is free. Each code is one SMS charged by Sendrail from prepaid credit. A login from a remembered device sends nothing.

= I lost my phone. How do I get in? =

Type one of your backup codes instead of the code from the SMS. Without backup codes, ask an administrator to switch SMS login off on your profile (Users → your user → "Switch off for this user").

= Nobody can log in. What now? =

Add `define( 'SENDRAIL_LOGIN_DISABLE', true );` to `wp-config.php`. Everybody then logs in with the password only. Fix the cause (usually the credit; the administration shows a warning with the reason) and remove the line. With WP-CLI you can switch it off for one user: `wp sendrail-login disable <user>`.

= What happens when the credit runs out? =

Sendrail refuses the messages, so codes are not sent. Users get in with backup codes, and the administration shows a warning. Logins are never let through without the second step. Sendrail e-mails the account owner when the credit runs low or runs out.

= How can I try it without paying or sending anything? =

Create a test key (it starts with `sr_test_`) in the Sendrail dashboard and save it as the API key. Nothing is sent and nothing is charged; the code is shown on the screen instead. That protects nothing, so the administration shows a warning as long as a test key is in use.

= Can the API key live outside the database? =

Yes: `define( 'SENDRAIL_LOGIN_API_KEY', '…' );` in `wp-config.php` takes precedence over the saved setting.

= Does it work with the WooCommerce login form? =

Yes. After the password the customer is taken to the page that asks for the code and then back to the shop. In the default settings customers and subscribers cannot switch SMS login on, because every code costs you an SMS; allow their role in the settings if you want that. The setting then appears under "Account details" in My account.

= Does it work with login forms that log in without reloading the page? =

Not reliably. Such a form (some themes and popup login plugins) gets a redirect to the code page instead of the answer it expects. Send users with SMS login to the standard login page.

= How long is a code valid and how many tries are there? =

Five minutes and five tries. At most three codes per number are sent in ten minutes. Backup codes are locked for 15 minutes after five wrong ones.

= Somebody who knows my password can lock my backup codes. Is that a bug? =

No, it is a deliberate trade-off. The backup codes are typed after the password, so only somebody who knows the password can try them, and after five wrong ones they are locked for 15 minutes for everybody, you included. That stops guessing; it cannot give anybody access. The code from the SMS keeps working during the lock. If it happens, change your password: somebody knows it.

= What can a user do whose role must use SMS login but who has not set it up yet? =

Log in with the password, read the site, set SMS login up (on the profile, or in My account of the shop) and log out. Everything else is refused until the number is confirmed: the rest of the administration, the REST API, XML-RPC, application passwords, uploads and the forms of the shop. Whoever knows the password at that moment can also set up their own number, so give the role the duty before you hand out accounts, or ask the users to set it up right away.

= Do application passwords skip the SMS code? =

Yes, by design. An application password is meant for a program (a mobile app, a backup service, the REST API or XML-RPC), which cannot type a code, so it must be guarded like a password: give each program its own, and revoke those you do not need under Users → Profile → Application Passwords. A user whose role must use SMS login cannot create or use application passwords until they have set SMS login up.

= What happens when I deactivate the plugin? =

Everybody logs in with the password only. The settings, the phone numbers, the backup codes and the remembered devices stay in the database, so that SMS login works again as before when the plugin is activated again. They are removed only when the plugin is deleted.

= What is stored about a user? =

The confirmed phone number, hashes of the backup codes and hashes of the remembered devices with their expiry, all in the user meta. Deleting the plugin removes them.

= Does it support personal data export and erasure? =

Yes. Tools → Export Personal Data includes the phone number, whether SMS login is on, the number of unused backup codes and the number of remembered devices with their expiry (not the hashes). Tools → Erase Personal Data removes the plugin's data of the user; a user whose role must use SMS login then has to set it up again at the next login. An exemption given by an administrator is kept, because it is an access setting of the site. Settings → Privacy offers a paragraph for your privacy policy.

== Screenshots ==

1. Settings: the API key, the connection test with the credit of the account, the roles that may or must use SMS login and the remembered devices.
2. The "SMS login" section of the user's profile after the number was confirmed, with the ten backup codes shown once.
3. The page that asks for the code from the SMS after the password.
4. The SMS login section in WooCommerce My account → Account details, where a customer switches it on with their mobile number.

== Changelog ==

= 1.0.4 =
* Translations come from translate.wordpress.org; the plugin no longer ships its own .po and .mo files.

= 1.0.3 =
* Sendrail sends codes to 41 European countries, not only to Czech numbers: the profile, the settings, the error messages and the readme say so.

= 1.0.2 =
* New: personal data exporter and eraser for the phone number, backup codes and remembered devices; the suggested privacy policy text says more.
* "Test connection" removes the warning about failed sends as soon as the connection works.
* Connection errors are explained in plain words ("the connection timed out", "the connection was refused or blocked by a firewall", DNS, TLS); the technical text is under "Technical details".
* The phone number field in WooCommerce My account looks like the other fields of the account form.
* Readme for readers outside the Czech Republic: Czech mobile numbers only, which Sendrail pages are in Czech, sender, trial, application passwords, deactivation; screenshots.

= 1.0.1 =
* Security: a user whose role must use SMS login and who has not set it up could still use the REST API, XML-RPC, application passwords, admin-ajax, admin-post, uploads and front-end forms (for example the WooCommerce account details) with the password alone. All of them are now refused until the setup is done.
* The API key is checked with Sendrail when it is saved; a refused key gives a clear error. The saved key is no longer printed in the settings page; an empty field keeps it and it can be removed.
* A new key or a successful connection test clears an old warning about failed sends.
* Errors of the Sendrail API are explained in plain words (and in Czech) instead of the English text of the API.
* The warning about failed sends uses correct plural forms and the date and time format of the site.
* The credit shown by "Test connection" no longer shows a literal `&nbsp;` in Czech.
* The profile and the settings tell apart "no API key" and the emergency switch SENDRAIL_LOGIN_DISABLE.
* `wp sendrail-login status` without a user lists who has SMS login, who must set it up and who is exempt (`--format=table|json|csv`).
* Uninstalling removes the plugin's transients too. Test codes (test keys only) are stored encrypted and shown only while they are valid.
* The code page shows the site's name and logo and links back to the page the visitor came from. Buttons of the shortcode and of My account use the theme's button style.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.3 =
Texts no longer say that codes go only to Czech numbers; Sendrail sends to 41 European countries. No change to the login.

= 1.0.2 =
Adds personal data export and erasure, clearer connection errors and a better-looking field in WooCommerce My account. No change to the login.

= 1.0.1 =
Security fix: users whose role must use SMS login can no longer use the REST API, XML-RPC or application passwords before they set it up. Recommended for all sites that use required roles.

= 1.0.0 =
First release.
