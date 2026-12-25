---
title: Background work
sidebar_position: 11
description: Queued notifications and mail, observers, events and the scheduler.
---

# Background work

## Queued work

| Class | Queue | Trigger |
| :--- | :--- | :--- |
| `CompanyManagement\Notifications\StaffInvitation` | Yes (`ShouldQueue`) | Staff invitation |
| `Sales\Notifications\ClientInvitation` | Yes (`ShouldQueue`) | Client portal invitation |
| `Marketing\Mail\MarketingEmail` | Sent directly by the command | Daily campaign run |
| `Marketing\Jobs\SyncResendContactJob` | Yes | `Registered` event with marketing consent |
| `Takeoff\Jobs\ProcessDrawingImport` | Yes (`cad-parsing`) | DXF upload or retry |

With `QUEUE_CONNECTION=database` (the default) nothing is sent until a worker runs:

```bash
php artisan queue:work --queue=default --tries=3
php artisan queue:work --queue=cad-parsing --tries=3 --timeout=20 --memory=128
php artisan queue:listen --queue=default,cad-parsing
php artisan queue:failed          # inspect failures
php artisan queue:retry all
```

Run the CAD command as a separate worker; DXF parsing is limited to 128 MiB and 20 seconds.
Keep the connection's `retry_after` greater than the job timeout. In tests
`QUEUE_CONNECTION=sync` is configured in `phpunit.xml`, so jobs run inline.

## Observers

Document numbering is the only observer responsibility today:

```php
final class BillingObserver
{
    public function creating(Billing $billing): void
    {
        if (empty($billing->billing_number)) {
            $billing->billing_number = $this->nextNumber($billing->company_id);
        }
    }
}
```

They are attached with the `#[ObservedBy([...])]` attribute on the model — no registration
needed.

## Events and listeners

`Marketing\Listeners\SyncResendContact` listens to Laravel's `Registered` event:

```php
public function handle(Registered $event): void
{
    if (! $event->user->marketing_opt_in) {
        return;
    }

    SyncResendContactJob::dispatch($event->user->id);
}
```

Laravel 13 discovers listeners automatically; there is no `EventServiceProvider` list to
maintain.

## Scheduler

`routes/console.php` defines one scheduled command:

```php
Schedule::command(SendDueMarketingEmails::class)
    ->dailyAt('09:00')
    ->withoutOverlapping();
```

Run it locally with `php artisan schedule:work`. In production add the standard cron entry:

```cron
* * * * * cd /path/to/structcrm && php artisan schedule:run >> /dev/null 2>&1
```

Without the cron entry (or a platform scheduler), marketing campaigns never send.

## Commands

| Command | Purpose |
| :--- | :--- |
| `marketing:send-due-emails` | Send every due campaign step to opted-in users |
| `inspire` | Laravel's sample command |

## Long-running work

There is no Horizon and no Redis requirement. If you introduce heavy work (PDF rendering,
image processing), keep it queued, give it a timeout, and add `failed_jobs` monitoring — the
`failed_jobs` table already exists.
