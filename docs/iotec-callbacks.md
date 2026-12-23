# ioTec callback configuration

NaraBox uses separate callback routes for incoming customer payments and outgoing
creator/partner payouts. Both routes use the server-only `IOTEC_WEBHOOK_TOKEN`.

## Collection

- Category: `Collection`
- Callback URL: `https://portal.naraboxtv.com/api/v1/iotec/webhook`
- Security Header: `X-NaraBox-IOTec-Token`
- Security Header Value: the exact production `IOTEC_WEBHOOK_TOKEN`

This one callback covers both Mobile Money and Card collections. The per-payment
card `redirectUrl` remains a browser navigation URL and is not proof of payment.

## Disbursement

NaraBox has an ioTec creator-payout implementation. Configure this entry before
enabling automatic ioTec payouts (it is harmless to register it in advance):

- Category: `Disbursement`
- Callback URL: `https://portal.naraboxtv.com/api/v1/iotec/disbursement-webhook`
- Security Header: `X-NaraBox-IOTec-Token`
- Security Header Value: the same production `IOTEC_WEBHOOK_TOKEN`

The disbursement route only updates withdrawal/payout records. It cannot grant a
subscription, rental, or purchase entitlement.

## Deployment

Do not expose `IOTEC_WEBHOOK_TOKEN` to browser or mobile environment variables.
After changing the production secret or deploying callback configuration, refresh
Laravel's cached configuration and restart queue workers:

```bash
php artisan optimize:clear
php artisan queue:restart
```

The callback is a fast path for `SentToVendor`, `Success`, and `Failed`.
Scheduled reconciliation must remain enabled because ioTec may not callback while
a transaction remains `Pending`.

## Safe manual request

Export the secret only in the current shell and use a known non-production test
reference. Never paste the token into source code or shell history.

```bash
read -s IOTEC_CALLBACK_SECRET
curl --request POST \
  --url https://portal.naraboxtv.com/api/v1/iotec/webhook \
  --header "Content-Type: application/json" \
  --header "X-NaraBox-IOTec-Token: ${IOTEC_CALLBACK_SECRET}" \
  --data '{"id":"dummy-provider-id","externalId":"NBX-IOT-DUMMY","status":"SentToVendor"}'
unset IOTEC_CALLBACK_SECRET
```

An authenticated but unmatched dummy callback returns HTTP `202`; it does not
create or fulfill a payment.
