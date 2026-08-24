# Mobile REST API — v1

Versioned REST API for the React Native / Expo client. It runs alongside the
existing Laravel web app and shares the same business logic, models, and database.

- **Base URL**: `https://your-domain.com/api/v1`
- **Content-Type**: `application/json`
- **Authentication**: `Authorization: Bearer <token>` (Laravel Sanctum personal access token)
- **Response envelope**:
  - Success: `{ "success": true, "message": "...", "data": {...} }`
  - Paged: `{ "success": true, "message": "...", "data": [...], "meta": { current_page, last_page, per_page, total } }`
  - Error: `{ "success": false, "message": "...", "errors": {...} }`

## HTTP Status Codes Used

| Code | Meaning |
|------|---------|
| 200  | OK |
| 201  | Created |
| 204  | No Content |
| 400  | Bad Request |
| 401  | Unauthenticated |
| 403  | Forbidden |
| 404  | Not Found |
| 422  | Validation error |
| 429  | Too Many Requests |
| 500  | Server error |

## Authentication

### POST /api/v1/auth/register
Body: `first_name`, `last_name`, `email`, `password`, `password_confirmation`.
**Response 201**: `data.token`, `data.user`, `data.email_verified` (false).
**Errors**: 422 validation.

### POST /api/v1/auth/login
Body: `email`, `password`, `device_name` (optional). **Response 200**: `data.token`, `data.user`, `data.email_verified`.
**Errors**: 403 suspended, 422 bad credentials/validation.

### GET /api/v1/auth/me  ·  POST /api/v1/auth/logout
Auth required. `me` returns the user; `logout` (204) revokes the current token.

### POST /api/v1/auth/password/email · POST /api/v1/auth/password/reset
Public, rate limited. Request a reset link, then reset with `email`, `token`, `password`, `password_confirmation`.

### POST /api/v1/auth/email/verification-notification · GET /api/v1/auth/email/verify/{id}/{hash}
Auth. Resend / verify email.

## Events

- `GET  /api/v1/events` — public; query `page`, `per_page`, `search`, `category`, `date`.
- `GET  /api/v1/events/{event}` — public detail.
- `GET  /api/v1/events/{event}/similar` — public.
- `GET  /api/v1/event-categories` — public.
- `POST /api/v1/events` — auth + organizer; multipart `media[]`.
- `PUT  /api/v1/events/{event}` — auth + event owner.
- `DELETE /api/v1/events/{event}` — auth + event owner (204).
- `POST /api/v1/events/{event}/like` — auth, rate limited.
- `POST /api/v1/events/{event}/save` — auth, rate limited.
- `GET/POST /api/v1/events/{event}/comments` — POST auth.
- `DELETE /api/v1/event-comments/{comment}` — auth + comment owner.
- `POST/DELETE /api/v1/events/{event}/waitlist` — auth.

## Organizers

- `GET  /api/v1/organizers` — public; query `search`, `verified`, paginated.
- `GET  /api/v1/organizers/{organizer}` — public + events.
- `POST /api/v1/organizers/{organizer}/follow` — auth, toggles follow.

## Trends

- `GET  /api/v1/trends` — public; query `location`, `editors_pick`, `sponsored`.
- `GET  /api/v1/trends/{trend}` — public.
- `POST /api/v1/trends` — auth (multipart `image`).
- `DELETE /api/v1/trends/{trend}` — auth + trend owner.
- `POST /api/v1/trends/{trend}/like` — auth, rate limited.
- `GET/POST /api/v1/trends/{trend}/comments` — POST auth.
- `DELETE /api/v1/trend-comments/{comment}` — auth + comment owner.

## Users

- `GET  /api/v1/users/{user}` — public; profile + counts + experiences.
- `GET  /api/v1/users/{user}/followers` — public, paginated.
- `GET  /api/v1/users/{user}/following` — public, paginated.
- `POST/DELETE /api/v1/users/{user}/follow` — auth, rate limited.
- `PUT  /api/v1/users/{user}` — auth + self; multipart `profile_pic`.
## Tickets

- `GET  /api/v1/tickets` — auth; paginated purchases.
- `GET  /api/v1/tickets/{ticket}` — auth + ticket owner.
- `GET  /api/v1/tickets/{ticket}/download` — auth + owner; returns PDF.
- `POST /api/v1/tickets/{ticket}/transfer` — auth + owner; body `recipient_email`; rate limited.
- `DELETE /api/v1/ticket-transfers/{transfer}` — auth + transfer sender.

## Payments

- `GET  /api/v1/payments/quote` — auth; query `event_id`, `tickets`, `ticket_type`, `quantity`, `promo_code`, `currency`. Returns server price quote.
- `POST /api/v1/payments/initialize` — auth; creates a pending purchase and returns a `payment_link`. Rate limited.
- `GET  /api/v1/payments/{purchase}` — auth + purchase owner; payment status.
- `POST /api/v1/payments/{purchase}/verify` — auth + purchase owner; body `transaction_id`; server verifies with provider.

> **Security**: Payment verification and callbacks happen on the Laravel server only. The mobile app never knows the Flutterwave secret key and cannot mark a payment as successful.

## Notifications

- `GET  /api/v1/notifications` — auth; paginated + `data.unread_count`.
- `GET  /api/v1/notifications/{notification}` — auth + owner.
- `POST /api/v1/notifications/{notification}/read` — auth + owner.
- `POST /api/v1/notifications/read-all` — auth.

## Messaging

- `GET  /api/v1/conversations` — auth; paginated + per-conversation `unread_messages_count`.
- `POST /api/v1/conversations` — auth; body `{ "recipient_id": 123 }`.
- `GET  /api/v1/conversations/{conversation}` — auth + participant.
- `GET  /api/v1/conversations/{conversation}/messages` — auth + participant; paginated.
- `POST /api/v1/conversations/{conversation}/messages` — auth + participant; body `type`, `body`, `event_id`, `reply_to_id`, `latitude`, `longitude`, `files` (multipart).
- `POST /api/v1/conversations/{conversation}/read` — auth + participant.
- `POST /api/v1/conversations/{conversation}/block` — auth + participant.
- `POST /api/v1/messages/{message}/react` — auth + participant; body `{ "emoji": "..." }`.
- `POST /api/v1/messages/{message}/report` — auth + participant; body `reason`.

## Rate Limiting

| Limiter | Limit | Applies to |
|---------|-------|------------|
| api | 60/min per user/IP | all authenticated `/api/v1` |
| auth | 10/min per IP | register, login |
| password | 5/min per IP | password email/reset |
| actions | 30/min per user/IP | likes, follows, saves, comments, messages, transfers, payment init |
- `GET  /api/v1/users/{user}/saved-events` — auth + self.