# Magento 2 Social Login

<a href="https://shop.yu.net.ua/customer/account/login/" target="_blank" rel="noopener noreferrer"><img alt="Live demo" src="https://img.shields.io/badge/demo-shop.yu.net.ua-2ea44f?style=for-the-badge"></a>

**🔗 Demo: <a href="https://shop.yu.net.ua/customer/account/login/" target="_blank" rel="noopener noreferrer">shop.yu.net.ua</a>**

Free, open-source Magento 2 extension: customers sign in and register with
Google, Facebook, Apple, X (Twitter), GitHub, LinkedIn, Microsoft, Amazon or
Yahoo. Built on top of [HybridAuth](https://hybridauth.github.io/), which
handles the OAuth protocol work (redirects, token exchange, CSRF `state`
validation), so the module stays small and focused on Magento integration.

![Social login buttons on the customer login page](docs/images/login-buttons.png)

## Supported providers

| Provider | Credentials | Notes |
|---|---|---|
| Google | Client ID / Client Secret | Email is always provided · [Get credentials](https://console.cloud.google.com/apis/credentials) |
| Facebook | App ID / App Secret | App must pass Facebook review for public use; accounts registered by phone may come without email · [Get credentials](https://developers.facebook.com/apps/) |
| X (Twitter) | Client ID / Client Secret | Enable "Request email from users" in the app settings, otherwise users are asked for their email · [Get credentials](https://developer.x.com/en/portal/dashboard) |
| GitHub | Client ID / Client Secret | Private emails are fetched via a separate API endpoint · [Get credentials](https://github.com/settings/developers) |
| Amazon | Client ID / Client Secret | [Get credentials](https://developer.amazon.com/loginwithamazon/console/site/lwa/overview.html) |
| Yahoo | Client ID / Client Secret | Needs OpenID Connect / Profile / Email permissions · [Get credentials](https://developer.yahoo.com/apps/) |
| LinkedIn | Client ID / Client Secret | Uses "Sign In with LinkedIn using OpenID Connect" (the modern product) · [Get credentials](https://www.linkedin.com/developers/apps) |
| Apple | Services ID / Team ID / Key ID / Private Key (.p8) | Requires a paid Apple Developer account; the private key is stored encrypted · [Get credentials](https://developer.apple.com/account/) |
| Microsoft | Application (client) ID / Client Secret | Register the app in Microsoft Entra ID → App registrations, for "any organizational directory and personal Microsoft accounts" · [Get credentials](https://portal.azure.com/) |

Every provider is independent: enable only the ones you need. The
"Get credentials" link in each row opens the developer console where you
register the app.

**Not supported:** Instagram (Meta shut down the Basic Display API in December
2024 — consumer "Login with Instagram" no longer exists), VK (no HybridAuth 3.x
adapter), Telegram (uses a Login Widget instead of OAuth — planned as a
separate feature).

## Requirements

- PHP >= 8.1
- Magento 2.4.x (declarative schema is used, so 2.4+ only)
- `hybridauth/hybridauth` ^3.0

## Installation

```bash
composer require yu-dev/module-social-login
bin/magento module:enable Yu_SocialLogin
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
```

The `hybridauth/hybridauth` library is a composer dependency of the module and
is installed automatically.

<details>
<summary>Manual installation (without composer)</summary>

Copy the module to `app/code/Yu/SocialLogin` and install the OAuth library
yourself — with a manual copy, composer does not know about the module's
dependencies:

```bash
composer require hybridauth/hybridauth:^3.0
```

Then run the same `bin/magento` commands as above.
</details>

The module ships disabled by default — nothing appears on the storefront until
you enable it in the admin, so it is safe to deploy first and configure later.

## Configuration

**Stores → Configuration → Customers → Social Media Login**

![Provider settings in the admin: credentials, sort order and the copyable Redirect URI](docs/images/admin-config.png)

- **General → Enabled** — master switch on top of the per-provider switches.
- Per provider:
  - **Enabled** — the button appears only when the provider is enabled *and*
    its credentials are filled in.
  - **Credentials** — see the table above; secrets are stored encrypted with
    Magento's standard config encryption.
  - **Sort Order** — buttons with lower values appear first on the login and
    registration pages.
  - **Redirect URI** — read-only field with a Copy button. Paste this exact
    value into the provider's developer console (authorized redirect / callback
    URL). It is generated from your store's base URL, so it is always correct
    for the scope you are editing.

Console links for every provider are in the
[Supported providers](#supported-providers) table above.

## How it works

1. The customer clicks a "Sign in with …" button on the login or registration
   page and goes through OAuth on the provider's side.
2. On callback the module resolves the profile. A social account is tied to
   an email only when the customer has proven they own that email:
   - the social account is already linked → the customer is logged in;
   - a customer with the same email already exists → linking is **refused**,
     even if the provider verified the email. Whoever registered that account
     may not own the address (anyone can register a password account with
     someone else's email when email confirmation is off), so the customer is
     asked to log in with their password and link the social account from
     their account area;
   - the email is new and verified by a provider whose verification mark is
     reliable (`trust_verified_email` in `etc/config.xml`: Google, X, GitHub,
     Yahoo, LinkedIn) → a new customer account is created (random password,
     standard welcome email), linked, and logged in;
   - the email is new but not verified, or comes from any other provider
     (Facebook, Amazon, Apple, Microsoft) → a one-time confirmation link is
     emailed to it. The account is created only after the customer opens the
     link and presses **Create Account**;
   - the provider returned no email (phone-registered Facebook accounts, X
     apps without the email permission, Apple "Hide My Email" edge cases) →
     the customer enters an email on a dedicated form and gets the same
     confirmation link.

   Confirmation links are valid for one hour, work once, and work only in
   the browser that asked for them. Without that last rule, someone could
   request a link for another person's email with their own social account,
   and the owner of the email, by opening the link, would create an account
   that the requester can sign in to. Only a SHA-256 hash of the token is
   stored (`yu_social_login_pending` table, expired rows removed by a daily
   cron job). The link page moves the token out of the address bar and shows
   a button instead of acting on open, because mail scanners follow links on
   their own. One social account gets at most one email a minute, and one
   address at most three emails an hour. The email template is set in
   **General → Email Confirmation Template**; the sender is the store's
   "Customer Registration" sender.
3. **My Account → Social Accounts** lists all providers with link/unlink
   actions.

   ![Social Accounts page in the customer account](docs/images/account-page.png) Multiple providers can be linked to one customer. Unlinking is
   always safe: every Magento customer has a password (a random one if the
   account was created via social login), so access is recoverable through
   the standard "Forgot password" flow.

Links between customers and social accounts live in the `yu_social_login`
table (unique index on provider + social user id, FK to `customer_entity`
with cascade delete).

## Customizing the buttons

Each button is a separate child block with its own template, so a theme can
change one button without touching the rest:

- **Restyle or replace one icon** — override a single small file in your
  theme: `Yu_SocialLogin/templates/social/buttons/<provider>.phtml`, or point
  the block to your own template via layout:

  ```xml
  <referenceBlock name="yu.social.button.google" template="Vendor_Theme::google.phtml"/>
  ```

- **Reorder buttons** — no code needed, use the Sort Order field in the admin.
- **Remove a button** — disable the provider in the admin, or
  `<referenceBlock name="yu.social.button.google" remove="true"/>` in a theme.
- **Add a provider** — see [Adding your own provider](#adding-your-own-provider)
  below: a third-party module can do it without changing this module.

## Adding your own provider

A provider is described entirely by configuration, so a third-party module can
add one **without changing a single file of this module** — `config.xml`,
`system.xml` and layout XML are all merged across modules. You need any
HybridAuth 3.x adapter and three small files. The example below adds Okta as a
module named `Acme_SocialLoginOkta`.

### 1. Declare the provider — `etc/config.xml`

The node under `yu_social_login` is the complete provider definition:

```xml
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="urn:magento:module:Magento_Store:etc/config.xsd">
    <default>
        <yu_social_login>
            <okta>
                <enabled>0</enabled>
                <sort_order>100</sort_order>
                <label>Okta</label>
                <adapter>Hybridauth\Provider\OktaOIDC</adapter>
                <required_fields>client_id,client_secret</required_fields>
                <encrypted_fields>client_secret</encrypted_fields>
                <trust_verified_email>1</trust_verified_email>
            </okta>
        </yu_social_login>
    </default>
</config>
```

- `label` — the brand name used on the button and in messages (fallback:
  capitalized code).
- `adapter` — the HybridAuth adapter class.
- `required_fields` — comma-separated credential fields that must be filled
  before the provider is considered configured; the button stays hidden until
  they are. There is no default — declare your own list.
- `encrypted_fields` — comma-separated fields stored encrypted. **Must match
  the fields your `system.xml` backs with `Backend\Encrypted`** (see step 2):
  a field listed here but stored plain — or the other way around — breaks the
  provider silently.
- `trust_verified_email` — `1` only if the adapter fills
  `Profile::$emailVerified` from a real verification claim of the provider.
  It allows signing in to an **existing** customer account with the same email;
  absent or `0` means such customers must link the provider from their account
  area. Check the adapter's source before enabling it: some adapters mark
  every returned email as verified.
- `<scope>` (optional) — overrides the adapter's default OAuth scope (the
  bundled Microsoft provider uses this to trim its consent screen).

### 2. Admin settings — `etc/adminhtml/system.xml`

Add a group to the existing `yu_social_login` section; the Redirect URI field
is rendered by this module's block and works for any provider code:

```xml
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="urn:magento:module:Magento_Config:etc/system_file.xsd">
    <system>
        <section id="yu_social_login">
            <group id="okta" translate="label" sortOrder="110" showInDefault="1" showInWebsite="1" showInStore="1">
                <label>Okta</label>
                <field id="enabled" translate="label" type="select" sortOrder="10" showInDefault="1" showInWebsite="1" showInStore="1">
                    <label>Enabled</label>
                    <source_model>Magento\Config\Model\Config\Source\Yesno</source_model>
                </field>
                <field id="client_id" translate="label" type="text" sortOrder="20" showInDefault="1" showInWebsite="1" showInStore="1">
                    <label>Client ID</label>
                </field>
                <field id="client_secret" translate="label" type="obscure" sortOrder="30" showInDefault="1" showInWebsite="1" showInStore="1">
                    <label>Client Secret</label>
                    <backend_model>Magento\Config\Model\Config\Backend\Encrypted</backend_model>
                </field>
                <field id="sort_order" translate="label comment" type="text" sortOrder="40" showInDefault="1" showInWebsite="1" showInStore="1">
                    <label>Sort Order</label>
                    <validate>validate-digits</validate>
                    <comment>Buttons with lower values appear first on the login and registration pages.</comment>
                </field>
                <field id="redirect_uri" translate="label" type="label" sortOrder="50" showInDefault="1" showInWebsite="1" showInStore="1">
                    <label>Redirect URI</label>
                    <frontend_model>Yu\SocialLogin\Block\Adminhtml\Config\RedirectUri</frontend_model>
                </field>
            </group>
        </section>
    </system>
</config>
```

### 3. The button — layout + template

`view/frontend/layout/yu_social_login_buttons.xml` (the handle is merged with
this module's own file, so your block simply joins the list and takes part in
the admin-driven sorting):

```xml
<?xml version="1.0"?>
<page xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
      xsi:noNamespaceSchemaLocation="urn:magento:framework:View/Layout/etc/page_configuration.xsd">
    <head>
        <css src="Acme_SocialLoginOkta::css/okta-button.css"/>
    </head>
    <body>
        <referenceBlock name="yu.social.buttons">
            <block class="Yu\SocialLogin\Block\Social\Button" name="acme.social.button.okta"
                   template="Acme_SocialLoginOkta::button.phtml">
                <arguments>
                    <argument name="provider_code" xsi:type="string">okta</argument>
                </arguments>
            </block>
        </referenceBlock>
    </body>
</page>
```

`view/frontend/templates/button.phtml` — copy any bundled template
(`view/frontend/templates/social/buttons/*.phtml` in this module) and replace
the CSS modifier and the inline SVG icon:

```php
<?php
/** @var \Yu\SocialLogin\Block\Social\Button $block */
/** @var \Magento\Framework\Escaper $escaper */
?>
<a class="yu-social-buttons__button yu-social-buttons__button--okta"
   href="<?= $escaper->escapeUrl($block->getAuthUrl()) ?>">
    <span class="yu-social-buttons__icon"><!-- inline SVG brand icon --></span>
    <span><?= $escaper->escapeHtml(__('Sign in with %1', $block->getLabel())) ?></span>
</a>
```

Plus a few lines of CSS for the brand colors in
`view/frontend/web/css/okta-button.css`:

```css
.yu-social-buttons__button--okta {
    border: 1px solid #191919;
    background: #191919;
    color: #fff;
}
```

### That's it

After `bin/magento setup:upgrade && bin/magento cache:flush` the provider
appears in the admin section, and its button shows up on the login and
registration pages as soon as it is enabled and its credentials are filled in.
Everything else — the OAuth flow, account creation and linking, the Social
Accounts page, unlink — works for the new provider automatically, driven by
the provider code.

The button visibility rule is central: the button renders only when the master
switch is on, the provider is enabled **and** every field from
`required_fields` is filled — so a half-configured provider can never show a
broken button.

**Non-standard credentials.** If your provider doesn't authenticate with the
usual client id/secret pair (like Apple, which signs a JWT with a private
key), the declarative part is not enough: add a plugin on
`Yu\SocialLogin\Model\HybridAuth::getAdapter()` to shape the `keys` config
array your adapter expects.

## Security

**Upgrading from 1.0.2 or earlier:** older versions could tie a social
account to a customer account that belongs to someone else:

- **1.0.0 – 1.0.1** linked a social account to an existing customer by email
  without checking that the email belonged to the person signing in (account
  takeover).
- **1.0.2** linked only verified emails from trusted providers, but still
  linked to existing accounts. An attacker could register a password account
  with someone else's email in advance; when the owner of the email later
  signed in with Google, the account was linked and the attacker kept access
  with the password. 1.0.0 – 1.0.2 also created accounts for unverified
  emails (Facebook and other untrusted providers, or the manual email form),
  leaving the requester's social account linked to an address they do not own.

1.1.0 closes both, but links created through these flaws stay in place. Such
a link looks like any other: it carries the victim's own email. The
suspicious ones are links to customers that existed before the link was made:

```sql
SELECT l.*, c.email AS customer_email, c.created_at AS customer_created_at
FROM yu_social_login l
JOIN customer_entity c ON c.entity_id = l.customer_id
WHERE l.created_at > c.created_at + INTERVAL 1 MINUTE;
```

For 1.0.2 the risky rows are those where the customer registered with a
password before the link appeared. Links to accounts created from an
untrusted provider's email (the link and the customer created at the same
moment, provider other than Google, X, GitHub, Yahoo or LinkedIn) are worth a
look too: the person who signed in may not own that email.

Removing a link is safe: the customer can link the social account again
from **My Account → Social Accounts** after signing in with their password.

**Compatibility:** `SocialLogin::resolve()` now returns `null` when a
confirmation email was sent, and `registerWithEmail()` is replaced by
`requestRegistration()` + `confirmRegistration()`. Code that calls or plugs
into these methods needs updating.

Please report vulnerabilities privately through GitHub's
"Report a vulnerability" form on the repository's Security tab.

## Troubleshooting

- **`redirect_uri_mismatch` (Google) or similar errors** — the URI registered
  in the provider console does not byte-for-byte match the one the module
  sends. Copy it from the Redirect URI field in the admin; watch for a missing
  trailing slash, `http://` vs `https://`, or `www.`.
- **Buttons don't show up** — check, in order: General → Enabled is *Yes*, the
  provider is enabled **and** its credentials are filled in, and the cache is
  flushed (`bin/magento cache:flush`).
- **Errors during callback** are logged to Magento's standard logs; the
  customer sees a friendly message and lands back on the login page.

## Author

Yuriy Akishin:
- 📧 Email: yuriy.akishin@gmail.com
- 💼 LinkedIn: https://www.linkedin.com/in/yuriyakishin/
- 💻 GitHub: https://github.com/yuriyakishin

## License

[MIT](LICENSE)
