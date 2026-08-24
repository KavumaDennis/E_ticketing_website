# React Native / Expo Integration Guide

This project adds a dedicated versioned REST API (`/api/v1/*`) to the existing
Laravel application. The React Native app is a **second client** of the same
backend and the same database — it never replaces the website, and it never gets
access to server-side secrets.

## 1. API Base URL

Set one base URL for your environment. For local development against `php artisan serve`:

```js
// config.js
const ENV = {
  dev:  'http://10.0.2.2:8000/api/v1', // Android emulator → host loopback
  web:  'http://localhost:8000/api/v1', // iOS simulator / browser
  prod: 'https://your-domain.com/api/v1',
};
export const API_URL = ENV.prod;
```

Use `expo-constants` / `Platform` to pick the right host automatically for the simulator vs. a physical device.

## 2. Authentication Flow (Sanctum personal access tokens)

1. **Register** or **Login** → the server returns a plain-text bearer token.
2. **Store** the token securely (expo-secure-store).
3. **Send** `Authorization: Bearer <token>` on every authenticated request.
4. On **logout**, call `POST /api/v1/auth/logout` and delete the stored token.

There is **no cookie / CSRF / stateful session** involved — this is a pure
token API. The existing web app’s session auth is completely separate.

### Example login request

```ts
export async function login(email: string, password: string) {
  const res = await fetch(`${API_URL}/auth/login`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ email, password, device_name: 'mobile' }),
  });
  const json = await res.json();
  if (!res.ok) throw new Error(json.message ?? 'Login failed');
  return json.data; // { token, user, email_verified }
}
```

### Authenticated request helper

```ts
export async function authed(url: string, token: string, options: RequestInit = {}) {
  const res = await fetch(`${API_URL}${url}`, {
    ...options,
    headers: {
      'Content-Type': 'application/json',
      'Authorization': `Bearer ${token}`,
      ...(options.headers || {}),
    },
  });
  return res.json();
}
```

## 3. Public API (no auth)

- `GET /events` — browse upcoming events.
- `GET /events/{id}` — event details.
- `GET /organizers`, `GET /organizers/{id}` — organizers.
- `GET /trends`, `GET /trends/{id}` — trends.

### Example event request

```ts
const data = await (await fetch(`${API_URL}/events?search=music&page=1&per_page=20`)).json();
// data.data.events[] , data.meta.{current_page,last_page,per_page,total}
```

### Example error response (422)

```json
{
  "success": false,
  "message": "Validation failed.",
  "errors": { "email": ["The email field is required."] }
}
```

## 4. File Uploads (multipart/form-data)

Likes profile pictures, event media, trend images, and message attachments all
accept multipart uploads. Use `FormData` and do **not** set `Content-Type`
manually — let React Native set the boundary.

```ts
const form = new FormData();
form.append('event_name', 'Concert');
form.append('category', 'Music');
form.append('location', 'Kampala');
form.append('venue', 'Lugogo');
form.append('event_date', '2026-09-20');
form.append('start_time', '18:00');
form.append('end_time', '22:00');
// @ts-ignore  React Native FormData file object
form.append('media', { uri, name: 'poster.jpg', type: 'image/jpeg' });

const res = await fetch(`${API_URL}/events`, {
  method: 'POST',
  headers: { 'Authorization': `Bearer ${token}` }, // no Content-Type
  body: form,
});
```

## 5. Payment Flow (safe)

Payment secrets never reach the app. The app only orchestrates a server-issued
checkout link:

1. `POST /api/v1/payments/quote` → get the price.
2. `POST /api/v1/payments/initialize` → server creates a pending purchase and returns `data.payment_link`.
3. Open `payment_link` (Flutterwave hosted checkout) in the browser/expo WebBrowser.
4. After the user completes payment, the Laravel **callback/webhook** verifies the
   transaction server-side and generates tickets.
5. Poll `GET /api/v1/payments/{purchase}` (or `POST .../verify` with a
   `transaction_id`) to update order status.

Never trust a client-side success value — rely on the status returned by Laravel.

## 6. Realtime (Laravel Echo + Reverb)

The existing app already uses Laravel Reverb. The mobile client can subscribe to
the same private channels by authenticating with Laravel Echo against
`/broadcasting/auth`. Use the Laravel Echo SDK for React Native:

```ts
import Echo from 'laravel-echo';
import Pusher from 'pusher-js/react-native';

global.Pusher = Pusher;

const echo = new Echo({
  broadcaster: 'pusher',
  key: process.env.REVERB_APP_KEY,
  wsHost: process.env.REVERB_HOST,
  wsPort: Number(process.env.REVERB_PORT),
  wssPort: Number(process.env.REVERB_PORT),
  forceTLS: false,
  encrypted: false,
  disableStats: true,
  authEndpoint: `${API_BASE_URL_OR_HOST}/broadcasting/auth`,
  auth: { headers: { Authorization: `Bearer ${token}` } },
});
```