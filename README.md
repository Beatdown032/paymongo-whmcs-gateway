# PayMongo WHMCS Payment Gateway Module

A production-ready WHMCS payment gateway module integrating PayMongo's full suite of payment methods including Credit/Debit Cards, GCash, Maya, GrabPay, Bank Transfers (DOB), and QR Ph payments.

---

## Table of Contents

1. [Features](#features)
2. [Requirements](#requirements)
3. [Installation Instructions](#installation-instructions)
4. [Webhook Setup Guide](#webhook-setup-guide)
5. [Admin Configuration](#admin-configuration)
6. [Sandbox Testing Instructions](#sandbox-testing-instructions)
7. [Production Deployment Checklist](#production-deployment-checklist)
8. [Architecture Overview](#architecture-overview)
9. [Example API Payloads](#example-api-payloads)
10. [Example Webhook Payloads](#example-webhook-payloads)
11. [Troubleshooting](#troubleshooting)
12. [Refund Support](#refund-support)

---

## Features

| Feature | Status |
|---|---|
| Credit/Debit Cards (Visa, Mastercard) | ✅ |
| GCash | ✅ |
| Maya (PayMaya) | ✅ |
| GrabPay | ✅ |
| Bank Transfers (DOB - BPI, UnionBank) | ✅ |
| QR Ph (InstaPay QR) | ✅ |
| Webhook signature verification | ✅ |
| Duplicate event prevention | ✅ |
| Refund support | ✅ |
| Sandbox/Test mode | ✅ |
| Debug logging | ✅ |
| Multi-currency validation | ✅ |
| CSRF-protected return URLs | ✅ |

---

## Requirements

- **WHMCS**: v8.0 or higher
- **PHP**: 8.1 or higher
- **PHP Extensions**: `curl`, `json`, `openssl`, `pdo_mysql`
- **Database**: MySQL 5.7+ or MariaDB 10.3+
- **SSL**: HTTPS required for webhook endpoint (PayMongo requirement)
- **PayMongo Account**: [Sign up at paymongo.com](https://dashboard.paymongo.com/signup)

---

## Installation Instructions

### Step 1: Upload Files

Upload the module files to your WHMCS installation. The directory structure must be:

```
whmcs/
└── modules/
    └── gateways/
        ├── paymongo.php                    ← Main gateway file
        ├── callback/
        │   └── paymongo.php               ← Callback/webhook handler
        ├── hooks/
        │   └── paymongo_hooks.php         ← WHMCS action hooks
        ├── lib/
        │   ├── PayMongoClient.php         ← API client
        │   ├── WebhookVerifier.php        ← Signature verifier
        │   └── PayMongoLogger.php         ← Logging utility
        └── logs/
            └── .htaccess                  ← Auto-created, blocks web access
```

**Upload via FTP/SFTP:**
```bash
scp -r modules/gateways/paymongo* user@yourserver:/path/to/whmcs/modules/gateways/
scp -r modules/gateways/callback/paymongo.php user@yourserver:/path/to/whmcs/modules/gateways/callback/
scp -r modules/gateways/lib/ user@yourserver:/path/to/whmcs/modules/gateways/lib/
scp -r modules/gateways/hooks/ user@yourserver:/path/to/whmcs/modules/gateways/hooks/
```

### Step 2: Set File Permissions

```bash
# Set correct permissions
chmod 644 modules/gateways/paymongo.php
chmod 644 modules/gateways/callback/paymongo.php
chmod 644 modules/gateways/lib/*.php
chmod 755 modules/gateways/logs/
```

### Step 3: Create Database Tables

Run the provided SQL script, or let WHMCS auto-create them on first activation:

```sql
-- From: database/install.sql
-- Run via phpMyAdmin or MySQL CLI:
mysql -u whmcs_user -p whmcs_database < database/install.sql
```

Or let automatic migration run on gateway activation (see hooks file).

### Step 4: Activate in WHMCS Admin

1. Log into **WHMCS Admin Panel**
2. Navigate to **Setup → Payment Gateways**
3. Click **All Payment Gateways** tab
4. Find **PayMongo** and click **Activate**
5. Configure your API keys (see [Admin Configuration](#admin-configuration))

---

## Webhook Setup Guide

Webhooks are **required** for asynchronous payment methods (GCash, Maya, GrabPay, bank transfers). Without webhooks, these payments may not be confirmed automatically.

### Step 1: Find Your Webhook URL

Your webhook endpoint URL is:
```
https://YOUR-WHMCS-DOMAIN.com/modules/gateways/callback/paymongo.php
```

### Step 2: Register Webhook in PayMongo Dashboard

1. Log into [PayMongo Dashboard](https://dashboard.paymongo.com)
2. Go to **Developers → Webhooks**
3. Click **Add Endpoint**
4. Enter your webhook URL
5. Select the following events:
   - `payment.paid`
   - `payment.failed`
   - `checkout_session.payment.paid`
   - `source.chargeable`
6. Click **Save**
7. Copy the **Webhook Secret** (starts with `whsec_...`)

### Step 3: Register Webhook via API (Alternative)

```bash
curl -X POST https://api.paymongo.com/v1/webhooks \
  -H "Authorization: Basic $(echo -n 'sk_live_YOUR_SECRET_KEY:' | base64)" \
  -H "Content-Type: application/json" \
  -d '{
    "data": {
      "attributes": {
        "url": "https://YOUR-WHMCS-DOMAIN.com/modules/gateways/callback/paymongo.php",
        "events": [
          "payment.paid",
          "payment.failed",
          "checkout_session.payment.paid",
          "source.chargeable"
        ]
      }
    }
  }'
```

### Step 4: Configure Webhook Secret in WHMCS

1. Copy the `whsec_...` value from the PayMongo dashboard
2. Paste it into the **Webhook Secret Key** field in WHMCS gateway settings

### Webhook Retry Behavior

PayMongo retries failed webhook deliveries with exponential backoff:
- 1st retry: 5 minutes after failure
- 2nd retry: 30 minutes after failure
- 3rd retry: 2 hours after failure

The module handles retries safely using the idempotency table (`mod_paymongo_events`). The same event will never be processed twice.

---

## Admin Configuration

Navigate to **WHMCS Admin → Setup → Payment Gateways → PayMongo**:

| Setting | Description | Example |
|---|---|---|
| **Public Key** | PayMongo Public Key | `pk_live_...` or `pk_test_...` |
| **Secret Key** | PayMongo Secret Key (stored encrypted) | `sk_live_...` or `sk_test_...` |
| **Webhook Secret** | Webhook signing secret | `whsec_...` |
| **Test Mode** | Enable sandbox environment | Toggle on/off |
| **Enable Credit/Debit Cards** | Accept card payments | Toggle |
| **Enable GCash** | Accept GCash | Toggle |
| **Enable Maya** | Accept Maya | Toggle |
| **Enable GrabPay** | Accept GrabPay | Toggle |
| **Enable Bank Transfers (DOB)** | Accept online banking | Toggle |
| **Enable QR Ph** | Accept InstaPay QR | Toggle |
| **Enable Debug Logging** | Log API calls to file | Toggle |
| **Payment Description** | Shown on checkout page | `Payment for Invoice #{invoice_id}` |

---

## Sandbox Testing Instructions

### Step 1: Get Test Keys

1. Log into [PayMongo Dashboard](https://dashboard.paymongo.com)
2. Toggle to **Test Mode** (top right)
3. Go to **Developers → API Keys**
4. Copy your `pk_test_...` and `sk_test_...` keys

### Step 2: Configure Test Mode in WHMCS

1. Enter your test keys in WHMCS gateway settings
2. Enable **Test / Sandbox Mode** toggle
3. Enable **Debug Logging** for detailed output

### Step 3: Test Card Numbers

Use these test card numbers on the PayMongo hosted checkout:

| Card Number | Type | Result |
|---|---|---|
| `4343434343434345` | Visa | ✅ Successful payment |
| `4571736000000075` | Visa | ❌ Declined (insufficient funds) |
| `5123456789012346` | Mastercard | ✅ Successful payment |
| `4000000000003220` | Visa 3DS | ✅ 3DS authentication required |

Use any future expiry date, any 3-digit CVV.

### Step 4: Test E-Wallets

For GCash/Maya testing in sandbox mode:
- The checkout page will show test e-wallet options
- Follow the on-screen instructions (usually just click "Authorize")
- Test GCash: Use phone `09XX XXX XXXX` and PIN `1234`

### Step 5: Verify Webhook Delivery

1. Make a test payment
2. Check PayMongo Dashboard → **Developers → Webhooks → Recent Deliveries**
3. Verify your endpoint received events with HTTP 200 responses
4. Check WHMCS gateway logs: **Admin → Utilities → Logs → Gateway Log**

### Step 6: Test Webhook Locally (Optional)

Use a tool like [ngrok](https://ngrok.com) to expose your local WHMCS to PayMongo:

```bash
# Install ngrok, then:
ngrok http 80

# Your webhook URL becomes:
# https://abc123.ngrok.io/modules/gateways/callback/paymongo.php
```

---

## Production Deployment Checklist

### Pre-Deployment

- [ ] WHMCS is on HTTPS with a valid SSL certificate
- [ ] PHP 8.1+ is installed on the server
- [ ] `curl`, `json`, `openssl`, `pdo_mysql` PHP extensions are enabled
- [ ] Live API keys obtained from PayMongo Dashboard
- [ ] Webhook registered with live PayMongo account
- [ ] Webhook secret key copied and configured in WHMCS
- [ ] Database tables created (`mod_paymongo_sessions`, `mod_paymongo_events`)
- [ ] Test mode is **DISABLED**
- [ ] Debug logging is **DISABLED** (or aware of storage implications)

### Security

- [ ] WHMCS admin panel is password-protected and on HTTPS
- [ ] Log directory (`modules/gateways/logs/`) is not web-accessible (`.htaccess` present)
- [ ] Secret API keys are stored in WHMCS database (never in code)
- [ ] Webhook endpoint requires HTTPS (PayMongo enforces this for live events)
- [ ] Server firewall allows inbound connections from PayMongo IP ranges

### Post-Deployment

- [ ] Make a live test payment with a real card
- [ ] Verify invoice is marked as paid in WHMCS
- [ ] Verify webhook is received (check PayMongo Dashboard → Webhooks)
- [ ] Test a refund from WHMCS admin panel
- [ ] Confirm email notifications are sent to client
- [ ] Set up monitoring/alerting for failed webhook deliveries

---

## Architecture Overview

### Why Payment Intents?

PayMongo's **Payment Intent** workflow is the recommended approach because:

1. **PCI Compliance**: Card data never touches your server — it goes directly from the browser to PayMongo's secure vault
2. **3D Secure Support**: Payment Intents natively handle 3DS authentication redirects
3. **Multi-method**: A single Intent can support cards, GCash, Maya, etc.
4. **Status Tracking**: Intents track the complete payment lifecycle (requires_payment_method → requires_action → processing → succeeded)

This module uses **Checkout Sessions** which wrap Payment Intents — providing a fully-hosted payment page that handles all the UI complexity.

### Why Webhooks Are Required?

Many Filipino payment methods are **asynchronous**:

- **GCash**: Customer opens GCash app, pays, app notifies PayMongo
- **Maya**: Similar mobile app flow
- **Bank Transfers**: Customer does banking online, bank notifies PayMongo
- **QR Ph**: Customer scans QR, pays in their banking app

In all these cases, the payment is completed **outside the browser session**. The customer may:
- Close the tab after scanning a QR code
- Have their browser crash mid-redirect
- Take time to complete payment in their banking app

**Webhooks are the only reliable mechanism** to receive payment confirmation in these scenarios. Without webhooks, asynchronous payments would never update WHMCS invoices.

### WHMCS Callback Flow

```
Customer clicks "Pay" on Invoice
         │
         ▼
paymongo_link() creates Checkout Session
         │
         ▼
Customer redirected to PayMongo hosted checkout
         │
    ┌────┴─────────────────┐
    │                       │
    ▼                       ▼
Customer completes      PayMongo sends
payment                 webhook event
    │                       │
    ▼                       ▼
Browser redirected to   /callback/paymongo.php
/callback/paymongo.php  (POST with signature)
?action=success             │
    │                  Verify HMAC signature
    ▼                       │
Verify via API          Check idempotency
    │                       │
    ▼                       ▼
addInvoicePayment()     addInvoicePayment()
    │                       │
    └─────────┬─────────────┘
              ▼
    Invoice marked as Paid
    Customer receives email
```

---

## Example API Payloads

### Create Checkout Session Request

```json
POST https://api.paymongo.com/v1/checkout_sessions
Authorization: Basic c2tfbGl2ZV9ZRVVSS0VZOg==

{
  "data": {
    "attributes": {
      "line_items": [
        {
          "currency": "php",
          "amount": 150000,
          "name": "Payment for Invoice #1042",
          "quantity": 1
        }
      ],
      "payment_method_types": ["card", "gcash", "paymaya", "grab_pay", "dob", "qrph"],
      "success_url": "https://yourdomain.com/modules/gateways/callback/paymongo.php?action=success&invoiceid=1042&token=abc123",
      "cancel_url": "https://yourdomain.com/modules/gateways/callback/paymongo.php?action=cancel&invoiceid=1042",
      "billing": {
        "email": "customer@example.com",
        "name": "Juan dela Cruz"
      },
      "metadata": {
        "invoice_id": "1042"
      },
      "reference_number": "1042",
      "description": "Payment for Invoice #1042",
      "statement_descriptor": "Invoice #1042",
      "show_description": true,
      "show_line_items": true
    }
  }
}
```

### Checkout Session Response

```json
{
  "data": {
    "id": "cs_live_abcdefghij1234567890",
    "type": "checkout_session",
    "attributes": {
      "type": "payment",
      "status": "active",
      "checkout_url": "https://checkout.paymongo.com/cs_live_abcdefghij1234567890",
      "reference_number": "1042",
      "payment_intent": {
        "id": "pi_live_xyz987654321",
        "type": "payment_intent",
        "attributes": {
          "amount": 150000,
          "currency": "PHP",
          "status": "awaiting_payment_method",
          "payment_method_allowed": ["card", "gcash", "paymaya"]
        }
      },
      "line_items": [
        {
          "amount": 150000,
          "currency": "php",
          "description": null,
          "images": [],
          "name": "Payment for Invoice #1042",
          "quantity": 1
        }
      ],
      "metadata": {
        "invoice_id": "1042"
      }
    }
  }
}
```

### Create Refund Request

```json
POST https://api.paymongo.com/v1/refunds
Authorization: Basic c2tfbGl2ZV9ZRVVSS0VZOg==

{
  "data": {
    "attributes": {
      "amount": 150000,
      "payment_id": "pay_live_abc123",
      "reason": "requested_by_customer",
      "notes": "WHMCS admin refund",
      "metadata": {
        "refund_source": "whmcs"
      }
    }
  }
}
```

---

## Example Webhook Payloads

### payment.paid Event

```json
{
  "data": {
    "id": "evt_live_abcdef123456",
    "type": "payment.paid",
    "attributes": {
      "type": "payment",
      "livemode": true,
      "data": {
        "id": "pay_live_xyz789",
        "type": "payment",
        "attributes": {
          "amount": 150000,
          "currency": "PHP",
          "status": "paid",
          "payment_intent_id": "pi_live_xyz987654321",
          "source": {
            "type": "card",
            "brand": "visa",
            "last4": "4345"
          },
          "metadata": {
            "invoice_id": "1042"
          },
          "paid_at": 1714985432
        }
      }
    }
  }
}
```

### checkout_session.payment.paid Event

```json
{
  "data": {
    "id": "evt_live_checkout123",
    "type": "checkout_session.payment.paid",
    "attributes": {
      "type": "checkout_session",
      "livemode": true,
      "data": {
        "id": "cs_live_abcdefghij1234567890",
        "type": "checkout_session",
        "attributes": {
          "status": "completed",
          "reference_number": "1042",
          "currency": "PHP",
          "metadata": {
            "invoice_id": "1042"
          },
          "line_items": [
            {
              "amount": 150000,
              "currency": "php",
              "name": "Payment for Invoice #1042",
              "quantity": 1
            }
          ],
          "payment_intent": {
            "id": "pi_live_xyz987654321",
            "attributes": {
              "amount": 150000,
              "status": "succeeded",
              "payments": [
                {
                  "id": "pay_live_xyz789",
                  "attributes": {
                    "amount": 150000,
                    "currency": "PHP",
                    "status": "paid",
                    "source": {
                      "type": "gcash"
                    }
                  }
                }
              ]
            }
          }
        }
      }
    }
  }
}
```

### source.chargeable Event (Legacy GCash Flow)

```json
{
  "data": {
    "id": "evt_live_source123",
    "type": "source.chargeable",
    "attributes": {
      "type": "source",
      "livemode": true,
      "data": {
        "id": "src_live_abc123",
        "type": "source",
        "attributes": {
          "amount": 150000,
          "currency": "PHP",
          "type": "gcash",
          "status": "chargeable",
          "metadata": {
            "invoice_id": "1042"
          },
          "redirect": {
            "checkout_url": "https://paymongo.com/redirect/src_live_abc123",
            "failed": "https://yourdomain.com/callback?action=fail",
            "success": "https://yourdomain.com/callback?action=success"
          }
        }
      }
    }
  }
}
```

---

## Troubleshooting

### Invoice Not Marked as Paid

**Symptoms**: Customer completed payment but invoice still shows "Unpaid"

**Checklist**:
1. Check WHMCS Gateway Log: **Admin → Utilities → Logs → Gateway Log**
2. Check PayMongo Dashboard → Webhooks → Recent Deliveries
3. Ensure webhook URL is HTTPS and publicly accessible
4. Verify webhook secret matches between PayMongo dashboard and WHMCS settings
5. Check PayMongo module logs: `modules/gateways/logs/paymongo-YYYY-MM.log`

**Common Causes**:
- Webhook URL is HTTP (not HTTPS) — PayMongo requires HTTPS for live webhooks
- Webhook secret misconfigured — signature verification fails silently
- Server is blocking inbound POST requests from PayMongo IPs
- WHMCS gateway not active — check it's enabled in Setup → Payment Gateways

---

### "Webhook Signature Verification Failed" in Logs

**Cause**: The webhook secret in WHMCS doesn't match what PayMongo signed with.

**Fix**:
1. Go to PayMongo Dashboard → Developers → Webhooks
2. Click on your webhook endpoint
3. Copy the "Signing Secret" (starts with `whsec_`)
4. Paste it into WHMCS Admin → Payment Gateways → PayMongo → Webhook Secret Key

---

### Duplicate Payments Being Recorded

**Cause**: Webhook retry + browser redirect both firing, or multiple webhook deliveries.

**Solution**: This is handled automatically by the `mod_paymongo_events` idempotency table. If you're seeing duplicates, ensure the table was created (run `database/install.sql`).

---

### "PayMongo only supports PHP" Error

**Cause**: Your WHMCS client's default currency is not PHP.

**Fix**:
1. WHMCS Admin → Setup → Currencies → Set PHP as active currency
2. Ensure clients can select PHP as their billing currency
3. Or add multi-currency conversion support if you need other currencies

---

### Gateway Not Appearing on Invoice Page

**Checklist**:
1. Module is activated: Admin → Setup → Payment Gateways → Manage Existing Gateways
2. Gateway is set to applicable: Check "Apply To" setting
3. Invoice currency is PHP
4. Client's country/group matches gateway restrictions (if any set)

---

### API Error: "The given data was invalid"

**Cause**: Usually a payment method type string is incorrect.

**Valid PayMongo payment method types**:
- `card` (not `credit_card`)
- `gcash` (lowercase)
- `paymaya` (not `maya`)
- `grab_pay` (with underscore)
- `dob` (Direct Online Banking)
- `qrph` (QR Ph)

---

### Webhook Events Not Arriving

**Checklist**:
1. Webhook is enabled in PayMongo dashboard (not disabled/paused)
2. Server is accessible from the internet (not behind VPN/firewall)
3. Server responds with HTTP 200 within 30 seconds
4. Check server error logs for PHP fatal errors

**Test webhook delivery manually**:
```bash
# Use PayMongo Dashboard → Webhooks → Send Test Event
# Or use the API:
curl -X POST https://api.paymongo.com/v1/webhooks/WEBHOOK_ID/enable \
  -H "Authorization: Basic $(echo -n 'sk_live_KEY:' | base64)"
```

---

## Refund Support

Refunds are supported for:
- ✅ Credit/Debit Card payments
- ✅ GCash payments (partial refunds supported)
- ✅ Maya payments
- ❌ Bank transfers (must be processed manually)

**To issue a refund from WHMCS**:
1. Go to **Admin → Billing → Invoices**
2. Open the paid invoice
3. Click **Transactions** tab
4. Click **Refund** next to the PayMongo transaction

The refund will be processed via PayMongo API and the customer will receive their funds within 5-10 business days.

---

## Support

- **PayMongo API Documentation**: https://developers.paymongo.com
- **PayMongo Support**: support@paymongo.com
- **WHMCS Developer Docs**: https://developers.whmcs.com/payment-gateways/

---

## License

MIT License — Free to use, modify, and distribute.
