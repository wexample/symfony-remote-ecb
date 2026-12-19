```php
$rate = $exchangeRateService->getRate('USD', 'EUR', new DateTimeImmutable('2026-03-02'));
$rate->rate;              // "0.922084"
$rate->date;              // the day the ECB published it
$euros = $rate->convert(100000);   // 1 000.00 USD in euro cents
```

A rate between two currencies other than the euro goes through the euro. A day without publication (weekend, holiday, today before 16:00) takes the last published day, up to a week back. A currency the ECB does not publish, or a day older than its history, gives null; a feed that cannot be read — out of reach, or not the XML the ECB publishes — throws `EcbException`, a php-remote `RemoteException` carrying the remote's key.

These are reference rates, for information and for accounting: what a bank applies to a payment differs.
