---
paths:
    - 'app/**'
    - 'config/**'
    - 'database/**'
    - 'resources/js/**'
    - 'routes/**'
---

# Date and time

- Keep `app.timezone` and database connection time zones in UTC. Normalize instants to UTC before binding them in queries or saving them through Eloquent. Laravel's default database date format drops the offset without converting the value.
- Use `config('app.business_timezone')` for business dates, scheduled jobs tied to local time, and business-facing displays. It defaults to `Asia/Tokyo` and can be configured with `APP_BUSINESS_TIMEZONE`.
- For queries over a business date, calculate both the start of that date and the start of the next date in the business time zone, convert each boundary to UTC, and use an inclusive lower bound and exclusive upper bound.
- Use a date-only value for calendar dates such as birth dates. For recurring schedules tied to a local time, retain the local time and its IANA time zone.
