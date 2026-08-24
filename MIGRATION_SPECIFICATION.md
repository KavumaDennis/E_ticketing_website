# AKAVAAKO EVENT TICKETING PLATFORM — COMPLETE MIGRATION SPECIFICATION

## React Native + Firebase Rebuild Document

---

**Generated:** July 31, 2026  
**Original Project:** Laravel 12 + Tailwind CSS 4 + Vite 7  
**Target:** React Native (Expo) + Firebase (Firestore, Auth, Functions, Storage, FCM, etc.)  
**Author:** AI Architecture Audit (Senior Software Architect)

---

# TABLE OF CONTENTS

1. [Executive Summary](#1-executive-summary)
2. [Business Overview](#2-business-overview)
3. [Technology Stack](#3-technology-stack)
4. [Current Architecture](#4-current-architecture)
5. [Folder Structure](#5-folder-structure)
6. [Features Inventory](#6-features-inventory)
7. [User Roles](#7-user-roles)
8. [Complete Screen Inventory](#8-complete-screen-inventory)
9. [Database Documentation](#9-database-documentation)
10. [API Documentation](#10-api-documentation)
11. [Authentication](#11-authentication)
12. [File Storage](#12-file-storage)
13. [Notifications](#13-notifications)
14. [Background Jobs](#14-background-jobs)
15. [Business Rules](#15-business-rules)
16. [Security Analysis](#16-security-analysis)
17. [Performance Analysis](#17-performance-analysis)
18. [Mobile Migration Challenges](#18-mobile-migration-challenges)
19. [Firebase Migration Plan](#19-firebase-migration-plan)
20. [React Native Architecture](#20-react-native-architecture)
21. [Recommended Libraries](#21-recommended-libraries)
22. [Recommended Folder Structure](#22-recommended-folder-structure)
23. [Feature-by-Feature Migration Plan](#23-feature-by-feature-migration-plan)
24. [Complete Development Roadmap](#24-complete-development-roadmap)
25. [Risks](#25-risks)
26. [Improvements](#26-improvements)
27. [MASTER REACT NATIVE REBUILD PROMPT](#27-master-react-native-rebuild-prompt)

---

# 1. EXECUTIVE SUMMARY

## Application Overview

**Akavaako** is a full-featured event ticketing marketplace that connects event organizers with ticket buyers. Organizers can create events, sell tickets (Regular, VIP, VVIP), manage their brand, and receive payouts. Users can discover events, purchase tickets, engage with a social feed called "Trends," follow organizers, and interact with other users through real-time messaging.

## Current Technology Stack

- **Backend:** Laravel 12 (PHP 8.2+)
- **Frontend:** Server-side rendered Blade templates + Tailwind CSS 4 + Vite 7
- **Database:** SQLite (development) / MySQL (production)
- **Payments:** Flutterwave (UGX primary currency, multi-currency support via FX)
- **Real-Time:** Laravel Reverb (WebSockets) + Laravel Echo + Pusher protocol
- **Social Auth:** Google OAuth via Laravel Socialite
- **Notifications:** Email (SMTP), WhatsApp (Twilio), In-app notifications (database)
- **PDF Generation:** barryvdh/laravel-dompdf
- **QR Codes:** endroid/qr-code, simplesoftwareio/simple-qrcode
- **Queue:** Database-driven queue
- **Cache:** Database-driven cache
- **Session:** Database-driven sessions

## Migration Target

- **Mobile Framework:** React Native with Expo (managed workflow)
- **Backend:** Firebase (Firestore, Cloud Functions, Firebase Auth, Cloud Storage, Cloud Messaging)
- **Authentication:** Firebase Auth (email/password, Google OAuth, phone)
- **Payments:** Flutterwave API (via Cloud Functions or direct)
- **Real-Time:** Firestore real-time listeners + Cloud Functions
- **Notifications:** Firebase Cloud Messaging (FCM) + Email (via Cloud Functions)
- **File Storage:** Firebase Cloud Storage
- **PDF Generation:** Cloud Functions (using pdf-lib or similar)
- **QR Codes:** React Native QR code library

---

# 2. BUSINESS OVERVIEW

## Problem Statement

Event organizers in Uganda (and East Africa) lack a modern, accessible platform to:
- Create and manage events with multiple ticket tiers
- Sell tickets online with mobile money and card payments
- Market their events through social features and paid promotions
- Manage ticket sales, attendee data, and financial payouts
- Communicate with attendees before, during, and after events

Ticket buyers lack:
- A centralized place to discover events
- A seamless mobile-first ticket purchasing experience
- Digital tickets with QR codes for easy check-in
- The ability to transfer tickets to friends
- Social features to see what events are trending

## Core Business Workflows

### Workflow 1: Event Discovery & Purchase
1. User browses events (homepage, categories, search, date filter)
2. User views event details (description, media, date/time, venue, ticket types/prices)
3. User selects ticket types and quantities (Regular, VIP, VVIP, or multi-ticket)
4. User enters promo code (optional) → discount applied
5. System calculates pricing (base total, discount, service fee, FX conversion)
6. User enters payment details → Flutterwave payment initialization
7. User is redirected to Flutterwave checkout
8. Flutterwave processes payment → callback to platform
9. Platform verifies transaction → marks purchase as "paid"
10. QR codes are generated for each ticket
11. Email + WhatsApp notification sent with ticket download link
12. In-app notification created for user and organizer
13. Organizer dashboard updates with new sale

### Workflow 2: Event Creation & Management
1. User registers as organizer (creates organizer profile)
2. Organizer creates event (name, category, location, venue, date, time, description, media)
3. Organizer sets ticket pricing (Regular, VIP, VVIP quantities and prices)
4. Organizer publishes event → event appears in discovery
5. Organizer can boost event (paid promotion) for higher visibility
6. Organizer can create promo codes for discounts
7. Organizer can send special offers to event savers/waitlist
8. Organizer views analytics dashboard (sales, views, revenue)
9. Organizer requests payouts for available balance
10. Organizer can manage team members with roles

### Workflow 3: Social Engagement (Trends)
1. Users create "Trend" posts (text + image/video) optionally linked to events
2. Other users can like, comment, and share trends
3. Trends appear in a feed sorted by popularity (likes + recency + boost)
4. Sponsored trends and editor's picks get higher visibility
5. Trends can be tagged with interests and locations
6. Trends boost engagement and event discoverability

### Workflow 4: Real-Time Messaging
1. Users can start private conversations with other users
2. Event attendees can join event-based group chats
3. Messages support text, images, files, location sharing, and event sharing
4. Messages have delivery receipts (sent → delivered → seen)
5. Users can react to messages with emojis
6. Users can block and report other users
7. Conversations can be archived, muted, cleared, or deleted
8. Presence detection shows online/offline status

### Workflow 5: Ticket Transfers
1. Ticket holder initiates transfer to recipient email
2. System generates unique transfer token
3. Recipient receives email with transfer link
4. Recipient accepts transfer (must have account or create one)
5. Ticket ownership is transferred

### Workflow 6: Organizer Payouts
1. Organizer accumulates earnings from ticket sales (minus platform fees)
2. Organizer requests payout from available balance
3. Admin reviews and processes payout (mobile money or bank transfer)
4. Payout status updates (pending → processing → completed)
5. Organizer can view payout history

### Workflow 7: Admin Management
1. Admin views dashboard with platform metrics
2. Admin manages users (view, delete)
3. Admin manages organizers (verify, edit, delete, view analytics)
4. Admin manages events (view, delete)
5. Admin manages trends (toggle editor's pick)
6. Admin manages FAQs (CRUD)
7. Admin manages reviews (delete)
8. Admin manages payouts (update status)
9. Admin manages promo codes (delete)
10. Admin manages payment flags (review, update)
11. Admin views finance overview

## User Journeys

### Guest User Journey
1. Lands on homepage → sees featured events, trending events, top organizers
2. Browses events by category or searches by keyword/location
3. Views event details, reads comments, sees similar events
4. Views organizer profile → sees their events
5. Views trends feed → sees posts, can't interact
6. Attempts to like/save/comment → prompted to register/login
7. Attempts to purchase → prompted to register/login
8. Can subscribe to newsletter

### Registered User Journey
1. Logs in (email/password or Google OAuth)
2. Dashboard: sees overview (saved events, tickets, following activity)
3. Discovers events → saves events, follows organizers
4. Purchases tickets → completes payment → receives digital tickets
5. Views tickets in dashboard → downloads PDF, views QR code
6. Creates trends → engages with community
7. Follows other users → builds network
8. Messages other users → real-time chat
9. Transfers tickets to friends
10. Manages profile, security settings, notifications

### Organizer Journey
1. Creates organizer profile (business name, contact, social links, branding)
2. Creates events with ticket types and pricing
3. Manages event media, ticket instructions
4. Views analytics (sales, revenue, views, trends)
5. Creates promo codes for marketing
6. Boosts events for visibility (paid promotion)
7. Manages team members (add/remove roles)
8. Requests payouts (mobile money or bank)
9. Receives notifications for new sales
10. Manages organizer settings

### Admin Journey
1. Logs in with admin credentials
2. Views admin dashboard (platform metrics)
3. Manages users, organizers, events, trends
4. Reviews and processes payout requests
5. Manages FAQs, reviews, promo codes
6. Handles payment flags and disputes
7. Updates organizer verification status

---

# 3. TECHNOLOGY STACK

## Current Stack (Laravel)

| Category | Technology |
|----------|-----------|
| Backend Framework | Laravel 12 |
| Language | PHP 8.2+ |
| Frontend | Blade Templates + Tailwind CSS 4 |
| Build Tool | Vite 7 |
| Database | SQLite (dev) / MySQL (prod) |
| Cache | Database-driven |
| Queue | Database-driven |
| Session | Database-driven |
| WebSockets | Laravel Reverb (Pusher protocol) |
| Payments | Flutterwave v3 API |
| Social Auth | Google OAuth (Laravel Socialite) |
| SMS/WhatsApp | Twilio API |
| Email | SMTP / Log driver |
| PDF | barryvdh/laravel-dompdf |
| QR Codes | endroid/qr-code |
| Testing | PHPUnit 11 |
| Container | Docker (Laravel Sail) |

## Target Stack (React Native + Firebase)

| Category | Technology |
|----------|-----------|
| Mobile Framework | React Native (Expo SDK 52+) |
| Language | TypeScript |
| Backend | Firebase (serverless) |
| Database | Firestore (NoSQL) |
| Auth | Firebase Auth (email, Google, phone) |
| File Storage | Firebase Cloud Storage |
| Functions | Firebase Cloud Functions (Node.js/TypeScript) |
| Push Notifications | Firebase Cloud Messaging (FCM) |
| Real-Time | Firestore listeners + Cloud Functions |
| Payments | Flutterwave API (via Cloud Functions proxy) |
| SMS/WhatsApp | Twilio API (via Cloud Functions) |
| Email | SendGrid / Mailgun (via Cloud Functions) |
| PDF Generation | Cloud Functions (pdf-lib, jspdf) |
| QR Codes | react-native-qrcode-svg |
| Maps | react-native-maps (Google Maps) |
| Image Picker | expo-image-picker |
| Camera | expo-camera |
| State Management | Zustand + React Query (TanStack Query) |
| Navigation | React Navigation (Expo Router) |
| Forms | React Hook Form + Zod |
| HTTP Client | Axios / Firebase SDK |
| CI/CD | GitHub Actions + EAS Build |
| Testing | Jest + React Native Testing Library |
| Analytics | Firebase Analytics |
| Crash Reporting | Firebase Crashlytics |
| Performance | Firebase Performance Monitoring |

---

# 4. CURRENT ARCHITECTURE

## High-Level Architecture (Laravel Monolith)

```
┌─────────────────────────────────────────────────────────────┐
│                    Client Browser                           │
│  (Blade Templates + Tailwind CSS + Vite Assets)             │
└─────────────────────────┬───────────────────────────────────┘
                          │ HTTP / WebSocket
                          ▼
┌─────────────────────────────────────────────────────────────┐
│                    Laravel Application                       │
│                                                             │
│  ┌──────────┐  ┌──────────┐  ┌──────────┐  ┌──────────┐   │
│  │  Routes  │  │  Middle- │  │ Controllers│ │  Views   │   │
│  │  web.php │  │  ware    │  │ (33 files) │ │ (Blade)  │   │
│  └──────────┘  └──────────┘  └──────────┘  └──────────┘   │
│                                                             │
│  ┌──────────┐  ┌──────────┐  ┌──────────┐  ┌──────────┐   │
│  │  Models  │  │ Services │  │  Events  │  │  Jobs    │   │
│  │ (30+)    │  │ (7)      │  │ (3)      │  │ (1)      │   │
│  └──────────┘  └──────────┘  └──────────┘  └──────────┘   │
│                                                             │
│  ┌──────────┐  ┌──────────┐  ┌──────────┐                  │
│  │  Mail    │  │ Policies │  │Observers │                  │
│  │ (3)      │  │ (2)      │  │ (2)      │                  │
│  └──────────┘  └──────────┘  └──────────┘                  │
└─────────────────────────────────────────────────────────────┘
                          │
                          ▼
┌─────────────────────────────────────────────────────────────┐
│                    External Services                         │
│                                                             │
│  Flutterwave  │  Twilio  │  Google OAuth  │  SMTP Email     │
│  (Payments)   │ (SMS/WA) │  (Social Auth) │  (Notifications)│
└─────────────────────────────────────────────────────────────┘
```

## Data Flow

1. **Request Lifecycle:** HTTP Request → Middleware (auth, verified, admin, throttle) → Controller → Service Layer → Model/DB → View → HTTP Response
2. **Payment Flow:** Client → Flutterwave Controller → EventCheckoutPricing Service → FxService → FlutterwaveService → Flutterwave API → Callback → Verification → Ticket Generation → Notifications
3. **Real-Time Flow:** Client → ChatController → Message Model → MessageSent Event → Laravel Reverb → WebSocket → Connected Clients
4. **Queue Flow:** Controller → Job Dispatch → Queue Table → Worker → Job Handler → Service → External API (Email/WhatsApp)

---

# 5. FOLDER STRUCTURE

## Current Project Structure

```
Event_ticketing_platform/
├── app/
│   ├── Console/Commands/
│   ├── Events/
│   │   ├── MessageDelivered.php
│   │   ├── MessageSeen.php
│   │   └── MessageSent.php
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── AdminController.php
│   │   │   ├── AuthController.php
│   │   │   ├── BoostController.php
│   │   │   ├── ChatController.php
│   │   │   ├── ContactController.php
│   │   │   ├── Controller.php
│   │   │   ├── DashboardController.php
│   │   │   ├── DiscoveryController.php
│   │   │   ├── EventsController.php
│   │   │   ├── ExperienceController.php
│   │   │   ├── FaqController.php
│   │   │   ├── FlutterwaveController.php
│   │   │   ├── ForgotPasswordController.php
│   │   │   ├── GeocodeController.php
│   │   │   ├── HomeController.php
│   │   │   ├── LikeController.php
│   │   │   ├── NewsletterController.php
│   │   │   ├── OrganizerAnalyticsController.php
│   │   │   ├── OrganizerFollowController.php
│   │   │   ├── OrganizerTeamController.php
│   │   │   ├── OrganizersController.php
│   │   │   ├── PaymentController.php
│   │   │   ├── PayoutController.php
│   │   │   ├── PresenceController.php
│   │   │   ├── ReviewController.php
│   │   │   ├── SavedEventController.php
│   │   │   ├── SocialAuthController.php
│   │   │   ├── TagController.php
│   │   │   ├── TicketController.php
│   │   │   ├── TierController.php
│   │   │   ├── TrendsController.php
│   │   │   ├── UserController.php
│   │   │   ├── VerificationController.php
│   │   │   └── WaitlistController.php
│   │   └── Middleware/
│   ├── Jobs/
│   │   └── SendTicketNotifications.php
│   ├── Mail/
│   │   ├── SpecialOfferMail.php
│   │   ├── TicketPurchased.php
│   │   └── TicketTransferMail.php
│   ├── Models/
│   │   ├── Contact.php
│   │   ├── Conversation.php
│   │   ├── ConversationParticipant.php
│   │   ├── Event.php
│   │   ├── EventComment.php
│   │   ├── EventCommentLike.php
│   │   ├── EventMedia.php
│   │   ├── EventView.php
│   │   ├── Experience.php
│   │   ├── ExperienceView.php
│   │   ├── Faq.php
│   │   ├── Like.php
│   │   ├── Message.php
│   │   ├── MessageAttachment.php
│   │   ├── MessageDelivery.php
│   │   ├── MessageReaction.php
│   │   ├── MessageRead.php
│   │   ├── NewsletterSubscription.php
│   │   ├── Notification.php
│   │   ├── Organizer.php
│   │   ├── OrganizerFollower.php
│   │   ├── OrganizerMember.php
│   │   ├── PaymentFlag.php
│   │   ├── PayoutRequest.php
│   │   ├── PromoCode.php
│   │   ├── Purchase.php
│   │   ├── Review.php
│   │   ├── SavedEvent.php
│   │   ├── Ticket.php
│   │   ├── TicketPurchase.php
│   │   ├── TicketTransfer.php
│   │   ├── Trend.php
│   │   ├── TrendComment.php
│   │   ├── TrendCommentLike.php
│   │   ├── TrendLike.php
│   │   ├── TrendMedia.php
│   │   ├── User.php
│   │   ├── UserFollow.php
│   │   └── Waitlist.php
│   ├── Observers/
│   │   ├── TicketPurchaseObserver.php
│   │   └── TrendObserver.php
│   ├── Policies/
│   │   ├── EventPolicy.php
│   │   └── TrendPolicy.php
│   ├── Providers/
│   │   └── AppServiceProvider.php
│   ├── Services/
│   │   ├── EventCheckoutPricing.php
│   │   ├── FlutterwaveService.php
│   │   ├── FxService.php
│   │   ├── NotificationService.php
│   │   ├── TicketFeeService.php
│   │   ├── TicketNotificationService.php
│   │   └── TrendRankingService.php
│   └── Support/
│       └── ContentFormatter.php
├── bootstrap/
├── config/
│   ├── app.php
│   ├── monetization.php (custom)
│   └── services.php (custom)
├── database/
│   ├── factories/ (8 factories)
│   ├── migrations/ (80+ migration files)
│   └── seeders/ (12 seeders)
├── public/
│   └── storage/ (uploads, qrcodes)
├── resources/
│   └── views/ (Blade templates)
├── routes/
│   └── web.php (331 lines, all routes)
├── storage/
├── tests/
├── .env.example
├── composer.json
├── package.json
├── vite.config.js
└── phpunit.xml
```

---

# 6. FEATURES INVENTORY

## Complete Feature List

### Authentication & User Management
- [x] User registration (email + password)
- [x] User login (email + password)
- [x] Google OAuth login
- [x] Email verification flow
- [x] Password reset (forgot password)
- [x] User profile management (name, username, bio, profile picture)
- [x] User privacy settings (DM privacy mode)
- [x] User blocking
- [x] User following/unfollowing
- [x] Account deletion
- [x] Last seen tracking

### Event Discovery
- [x] Homepage with featured/top events
- [x] Event listing with pagination
- [x] Category filtering
- [x] Search by name or location
- [x] Date-based filtering (tomorrow, week, weekend, month)
- [x] Calendar view
- [x] Discovery page (curated)
- [x] Tag-based browsing
- [x] Location autocomplete (geocoding)
- [x] "Also bought" recommendations

### Event Management
- [x] Create event (name, category, location, venue, date, time, description, media)
- [x] Edit event
- [x] Delete event
- [x] Upload event media (images + videos, up to 5 files)
- [x] Ticket type configuration (Regular, VIP, VVIP)
- [x] Ticket pricing (price per type)
- [x] Ticket quantity/inventory per type
- [x] Event boosting (paid promotion)
- [x] Event comments (threaded)
- [x] Event comment likes
- [x] Event view tracking
- [x] Event sold-out detection
- [x] Waitlist management

### Ticket Purchasing
- [x] Multi-ticket checkout (mix Regular/VIP/VVIP)
- [x] Promo code application
- [x] Service fee calculation (based on organizer tier)
- [x] FX conversion (multi-currency support)
- [x] Flutterwave payment initialization
- [x] Flutterwave payment callback/verification
- [x] Payment amount verification
- [x] Currency mismatch detection
- [x] QR code generation per ticket
- [x] Ticket purchase confirmation
- [x] In-app notification for purchase
- [x] Organizer notification for sale

### Ticket Management
- [x] View purchased tickets
- [x] Download ticket as PDF
- [x] QR code display
- [x] Ticket transfer to email
- [x] Transfer token generation
- [x] Transfer acceptance flow
- [x] Transfer cancellation
- [x] Order history

### Organizer System
- [x] Organizer profile creation
- [x] Business details (name, email, website, description)
- [x] Social media links (Facebook, Instagram, Twitter, LinkedIn)
- [x] Branding (logo, background, ticket customization)
- [x] Payout information (mobile money, bank account)
- [x] Organizer tier system (Free, Pro, Elite)
- [x] Tier upgrade (paid)
- [x] Team management (add members with roles)
- [x] Organizer verification
- [x] Google Analytics / Facebook Pixel integration
- [x] Tax ID
- [x] Authorized emails for notifications

### Organizer Analytics
- [x] Sales overview (total revenue, tickets sold)
- [x] Event performance metrics
- [x] Promo code management (create, toggle, track usage)
- [x] Payout history and requests
- [x] Available balance calculation
- [x] Retargeting (send offers to event savers/waitlist)

### Social Features (Trends)
- [x] Create trend posts (text + image/video)
- [x] Link trends to events
- [x] Trend feed (sorted by popularity)
- [x] Like trends
- [x] Comment on trends (threaded)
- [x] Like trend comments
- [x] Share trends
- [x] Interest tags
- [x] Location tagging
- [x] Sponsored trends
- [x] Editor's picks
- [x] Boost levels (paid promotion)
- [x] Trend media (images + videos)

### Real-Time Messaging
- [x] Private conversations
- [x] Event-based group chats
- [x] Text messages
- [x] Image/file attachments
- [x] Location sharing
- [x] Event sharing
- [x] Reply to messages (threads)
- [x] Emoji reactions
- [x] Delivery receipts (sent → delivered → seen)
- [x] Conversation archiving
- [x] Conversation muting
- [x] Conversation clearing
- [x] Conversation deletion
- [x] User blocking
- [x] User reporting
- [x] Presence detection (online/offline)
- [x] Broadcast to event attendees

### Notifications
- [x] In-app notifications (database-driven)
- [x] Ticket purchase confirmation
- [x] Sale notification to organizer
- [x] Mark as read (single)
- [x] Mark all as read
- [x] Email notifications (ticket purchased, special offers, ticket transfers)
- [x] WhatsApp notifications (ticket delivery via Twilio)
- [x] Notification types (info, success, warning)

### Admin Dashboard
- [x] Platform overview metrics
- [x] User management (list, delete)
- [x] Organizer management (list, verify, edit, delete, analytics)
- [x] Event management (list, delete)
- [x] Finance overview
- [x] FAQ management (CRUD)
- [x] Review management (list, delete)
- [x] Trend management (list, toggle editor's pick)
- [x] Payout management (list, update status)
- [x] Promo code management (list, delete)
- [x] Payment flag management (list, update)

### User Experiences (Stories)
- [x] Create experiences (image/video that expires in 24h)
- [x] View others' experiences
- [x] Experience view tracking

### Newsletter
- [x] Subscribe to newsletter
- [x] Unsubscribe from newsletter

### Contact & Support
- [x] Contact form (name, email, phone, message)
- [x] FAQ page
- [x] Terms of service page
- [x] Privacy policy page
- [x] Payment policy page

### Monetization & Boosting
- [x] Service fee calculation (tier-based)
- [x] Organizer tier upgrade (paid)
- [x] Event boosting (paid, temporary)
- [x] Trend boosting (paid, levels, temporary)
- [x] Promo codes (percentage or fixed discount)
- [x] FX conversion for multi-currency payments

---

# 7. USER ROLES

## Role 1: Guest (Unauthenticated User)

**Permissions:**
- View homepage, events, and trends
- Browse events by category, search, date
- View event details and comments
- View organizer profiles
- View trend posts
- Subscribe to newsletter
- Submit contact form
- View FAQ, terms, privacy, payment policy pages

**Restrictions:**
- Cannot like, save, or comment on events
- Cannot create trends or interact with them
- Cannot purchase tickets
- Cannot message other users
- Cannot access dashboard
- Cannot follow organizers or users

## Role 2: Registered User (Buyer)

**Permissions:**
- All Guest permissions
- Update profile (name, username, bio, profile picture)
- Like/unlike events
- Save/unsave events
- Comment on events
- Purchase tickets (multi-ticket checkout)
- View and download purchased tickets
- Transfer tickets to other users
- Create trends (posts)
- Like and comment on trends
- Follow/unfollow other users
- Follow/unfollow organizers
- Send and receive messages
- Create experiences (stories)
- View dashboard (overview, tickets, orders, saved, calendar, following)
- Manage notification preferences
- Block/report users
- Change password
- Delete account

## Role 3: Organizer

**Permissions:**
- All Registered User permissions
- Create organizer profile
- Update organizer settings (business info, branding, payout info)
- Create, edit, delete events
- Upload event media (images + videos)
- Set ticket types and pricing
- View event analytics
- View sales data and revenue
- Create and manage promo codes
- Boost events (paid)
- View payout history
- Request payouts
- Manage team members (add, remove, assign roles)
- Receive notifications for ticket sales
- Send special offers to event savers

**Organizer Tiers:**

| Tier | Fee Structure | Features |
|------|--------------|----------|
| Free | Higher platform fee | Basic event management |
| Pro | Lower platform fee | Enhanced analytics, promo codes |
| Elite | Lowest platform fee | All features, priority support, custom branding |

**Organizer Roles (Team Members):**

| Role | Permissions |
|------|-------------|
| Owner | Full access (creator) |
| Admin | Event management, analytics, payouts |
| Editor | Event creation and editing |
| Viewer | Read-only access to analytics |

## Role 4: Administrator

**Permissions:**
- All Registered User permissions
- Access admin dashboard
- View all users (list, delete)
- View all organizers (verify, edit, delete, analytics)
- View all events (list, delete)
- View finance overview
- Manage FAQs (CRUD)
- Manage reviews (delete)
- Manage trends (toggle editor's pick)
- Manage payouts (update status)
- Manage promo codes (delete)
- Manage payment flags (review, update)

---

# 8. COMPLETE SCREEN INVENTORY

## Screen 1: Homepage

**Screen Name:** Homepage  
**Purpose:** Landing page showcasing featured events, trending events, top organizers, and site-wide call-to-action  
**Inputs:** None (read-only, scrollable)  
**Outputs:** List of events, organizer cards, newsletter signup  
**Buttons:** "View Event" on each event card, "Follow" on organizers, "Subscribe" for newsletter  
**Navigation:** Links to events list, categories, organizer profiles, event details  
**Validation:** None  
**API calls:** GET / (homepage data), POST /newsletter/subscribe  
**Database interaction:** Events (upcoming, with likes count), Organizers (top by events count)  
**Business rules:** Show top event by likes first, upcoming events sorted by recency, top 5 organizers  
**Error handling:** Graceful fallback if no events exist  
**Permissions:** Public (no auth required)  
**State management requirements:** Events list, organizers list, newsletter form state  
**Offline considerations:** Cache last loaded events, show skeleton loading  
**Expected animations:** Fade-in event cards, pull-to-refresh  
**Loading states:** Skeleton cards for events  
**Empty states:** "No upcoming events at the moment" message  

## Screen 2: Events List

**Screen Name:** All Events  
**Purpose:** Browse all upcoming events with search, category filter, and pagination  
**Inputs:** Search query, category dropdown  
**Outputs:** Paginated event cards with image, name, date, location, price  
**Buttons:** "View Event" on each card, pagination (load more)  
**Navigation:** To event details, category filter changes results  
**Validation:** None  
**API calls:** GET /events?search=&category=&page=  
**Database interaction:** Events (upcoming, filtered, paginated)  
**Business rules:** Only upcoming events, paginated 10 per page, AJAX for infinite scroll  
**Error handling:** "No events found" for empty results  
**Permissions:** Public  
**State management requirements:** Search query, selected category, pagination cursor, events list  
**Offline considerations:** Cache last search results  
**Expected animations:** Card fade-in, pull-to-refresh  
**Loading states:** Skeleton grid  
**Empty states:** "No events found matching your criteria"  

## Screen 3: Category Page

**Screen Name:** Category Events  
**Purpose:** Browse events filtered by a specific category  
**Inputs:** Search query within category  
**Outputs:** Paginated event cards filtered by category  
**Buttons:** "View Event" on each card  
**Navigation:** From category selection on homepage  
**Validation:** None  
**API calls:** GET /categories/{category}?search=&page=  
**Database interaction:** Events (upcoming, by category, paginated)  
**Business rules:** Same as events list but pre-filtered by category  
**Permissions:** Public  
**State management requirements:** Similar to All Events  
**Offline considerations:** Cache category results  
**Expected animations:** Card fade-in  
**Loading states:** Skeleton grid  
**Empty states:** "No events in this category"  

## Screen 4: Event Details

**Screen Name:** Event Detail  
**Purpose:** Show full event details, media gallery, ticket selection, comments, similar events, "also bought"  
**Inputs:** Ticket type selection (Regular/VIP/VVIP), quantity picker, promo code, comment text  
**Outputs:** Event info, media, ticket pricing table, comments section, similar events  
**Buttons:** "Buy Ticket" (opens payment), "Like" (heart), "Save" (bookmark), "Share", "Join Waitlist" (if sold out), "Post Comment", "View Organizer", "Follow Organizer"  
**Navigation:** To payment page, organizer profile, similar events, comment replies  
**Validation:** Ticket quantity must be > 0, promo code format, comment max 500 chars  
**API calls:** GET /events/{id}, POST /events/{id}/like, POST /events/{id}/save, POST /events/{event}/comment, POST /events/comment/{comment}/like, DELETE /events/comment/{comment}  
**Database interaction:** Event (with relations), TicketPurchases (for "also bought"), EventViews (record view), EventComments  
**Business rules:** Show sold-out badge if all tickets sold, show "also bought" based on same buyers, record view, show waitlist option if sold out  
**Error handling:** 404 if event not found, 401 for unauthorized interactions  
**Permissions:** Public viewing, auth required for like/save/comment  
**State management requirements:** Selected ticket types and quantities, liked/saved state, comments list, promo code input  
**Offline considerations:** Cache event details, comments  
**Expected animations:** Media gallery swipe, comment slide-in, like heart animation  
**Loading states:** Full-screen skeleton while loading  
**Empty states:** "No comments yet. Be the first to comment!"  

## Screen 5: Payment/Checkout Page

**Screen Name:** Ticket Checkout  
**Purpose:** Review ticket selection, apply promo code, enter payment details, select currency  
**Inputs:** Quantity adjustments (optional), promo code, currency selection, email, phone, name  
**Outputs:** Order summary (tickets, prices, discount, service fee, total), Flutterwave payment link  
**Buttons:** "Proceed to Payment" (initializes Flutterwave), "Apply Promo"  
**Navigation:** To Flutterwave hosted payment page, then back to callback  
**Validation:** Valid email, valid phone, valid promo code, quantity > 0, total > 0  
**API calls:** POST /flutterwave/pay (initialize payment), GET /payment/fx-quote  
**Database interaction:** Events (pricing), PromoCodes (validation), TicketPurchases (creation)  
**Business rules:** Calculate pricing via EventCheckoutPricing service, apply promo, calculate FX, create pending purchase record, redirect to Flutterwave  
**Error handling:** Invalid promo code message, payment initialization failure, expired promo code  
**Permissions:** Auth required, email verified  
**State management requirements:** Selections, pricing breakdown, promo code, loading/processing state  
**Offline considerations:** Can't work offline (payment requires network)  
**Expected animations:** Price calculation animation, loading spinner during payment init  
**Loading states:** Processing payment spinner  
**Empty states:** N/A (redirect if no event)  

## Screen 6: Payment Callback

**Screen Name:** Payment Result  
**Purpose:** Handle Flutterwave payment callback (success or failure)  
**Inputs:** Query parameters from Flutterwave (status, tx_ref, transaction_id)  
**Outputs:** Success page with ticket info, or failure page with error message  
**Buttons:** "View Tickets" (on success), "Try Again" (on failure)  
**Navigation:** To ticket view on success, back to checkout on failure  
**Validation:** Flutterwave verification (amount, currency, tx_ref match)  
**API calls:** GET /flutterwave/callback (handles verification server-side)  
**Database interaction:** TicketPurchases (update status), Tickets (create with QR codes), Notifications (create), PromoCodes (increment usage)  
**Business rules:** Verify transaction, check amount/currency match, generate tickets, send notifications, redirect appropriately  
**Error handling:** Mismatch detection → mark as failed, log warning  
**Permissions:** Public (redirect-based)  
**State management requirements:** Payment status, ticket data  
**Offline considerations:** N/A  
**Expected animations:** Success checkmark or failure X animation  
**Loading states:** Verification loading spinner  
**Empty states:** N/A  

## Screen 7: Ticket View

**Screen Name:** Ticket Details  
**Purpose:** View purchased ticket with QR code, event details, download PDF  
**Inputs:** None  
**Outputs:** QR code, ticket code, event info, purchase details  
**Buttons:** "Download PDF", "Transfer Ticket", "View Event", "Share Ticket"  
**Navigation:** To event details, transfer flow  
**Validation:** Ticket ownership check  
**API calls:** GET /ticket/view/{purchase}, GET /ticket/{code}/download (PDF)  
**Database interaction:** TicketPurchases, Tickets, Events  
**Business rules:** Show QR code for each ticket, allow download only for owner, show transfer button if not already transferred  
**Error handling:** 404 if not found, 403 if not owner  
**Permissions:** Auth required, ticket owner only  
**State management requirements:** Ticket data, QR code display  
**Offline considerations:** Cache ticket data, QR code can be saved locally  
**Expected animations:** QR code fade-in, ticket card flip  
**Loading states:** Loading ticket details  
**Empty states:** N/A  

## Screen 8: Ticket Transfer

**Screen Name:** Transfer Ticket  
**Purpose:** Transfer a ticket to another person via email  
**Inputs:** Recipient email address  
**Outputs:** Confirmation message, transfer status  
**Buttons:** "Send Transfer", "Cancel Transfer"  
**Navigation:** Back to ticket view  
**Validation:** Valid email format, not transferring to self, ticket not already in pending transfer  
**API calls:** POST /ticket/{ticket}/transfer, POST /ticket/transfer/{transfer}/cancel, GET /ticket/transfer/accept/{token}  
**Database interaction:** TicketTransfers (create, update), Tickets (check status)  
**Business rules:** Generate unique token, send email to recipient, allow cancel if pending, expire after 48h  
**Error handling:** Invalid email, transfer already pending, ticket already transferred  
**Permissions:** Auth required, ticket owner only  
**State management requirements:** Transfer status, email input, loading state  
**Offline considerations:** Requires network to initiate transfer  
**Expected animations:** Slide-up confirmation, email sent animation  
**Loading states:** Sending transfer spinner  
**Empty states:** N/A  

## Screen 9: User Dashboard - Overview

**Screen Name:** Dashboard Overview  
**Purpose:** Central hub showing saved events, upcoming tickets, recent activity, following updates  
**Inputs:** None  
**Outputs:** Summary cards (saved events count, tickets count, following count), recent activity feed  
**Buttons:** "View All" for each section, quick action buttons  
**Navigation:** To saved events, tickets, orders, following, profile  
**Validation:** None  
**API calls:** GET /user/dashboard  
**Database interaction:** User (with relations), SavedEvents, TicketPurchases, Tickets, UserFollows, Notifications  
**Business rules:** Show active saved events, upcoming tickets, unread notifications count  
**Error handling:** Graceful if data missing  
**Permissions:** Auth required, email verified  
**State management requirements:** Dashboard data, unread counts  
**Offline considerations:** Cache dashboard data  
**Expected animations:** Card slide-in, count badge animations  
**Loading states:** Skeleton dashboard cards  
**Empty states:** "Welcome! Start exploring events"  

## Screen 10: User Dashboard - My Tickets

**Screen Name:** My Tickets  
**Purpose:** View all purchased tickets with status  
**Inputs:** None  
**Outputs:** List of tickets with event name, date, ticket type, QR code, status  
**Buttons:** "View Ticket", "Download"  
**Navigation:** To individual ticket view  
**Validation:** None  
**API calls:** GET /user/dashboard/tickets  
**Database interaction:** TicketPurchases (by user, with event and tickets)  
**Business rules:** Show only paid tickets, sort by purchase date (newest first)  
**Error handling:** None  
**Permissions:** Auth required  
**State management requirements:** Tickets list  
**Offline considerations:** Cache tickets list  
**Expected animations:** List item slide-in  
**Loading states:** List skeleton  
**Empty states:** "You haven't purchased any tickets yet"  

## Screen 11: User Dashboard - My Orders

**Screen Name:** Order History  
**Purpose:** View all purchase transactions with status  
**Inputs:** None  
**Outputs:** List of orders with reference, event, amount, status, date  
**Buttons:** "View Details"  
**Navigation:** To ticket view for paid orders  
**Validation:** None  
**API calls:** GET /user/dashboard/orders  
**Database interaction:** TicketPurchases (by user, all statuses)  
**Business rules:** Show all purchases (pending, paid, failed), sort by date  
**Error handling:** None  
**Permissions:** Auth required  
**State management requirements:** Orders list  
**Offline considerations:** Cache orders  
**Expected animations:** List item slide-in  
**Loading states:** List skeleton  
**Empty states:** "No orders yet"  

## Screen 12: User Dashboard - Saved Events

**Screen Name:** Saved Events  
**Purpose:** View and manage saved/bookmarked events  
**Inputs:** None  
**Outputs:** Grid of saved events  
**Buttons:** "Remove Save", "View Event"  
**Navigation:** To event details  
**Validation:** None  
**API calls:** GET /user/dashboard/saved  
**Database interaction:** SavedEvents (by user, with event)  
**Business rules:** Show only upcoming saved events, sorted by date  
**Error handling:** None  
**Permissions:** Auth required  
**State management requirements:** Saved events list  
**Offline considerations:** Cache saved events  
**Expected animations:** Card grid animation  
**Loading states:** Grid skeleton  
**Empty states:** "You haven't saved any events yet"  

## Screen 13: User Dashboard - Following

**Screen Name:** Following  
**Purpose:** View organizers and users being followed  
**Inputs:** None  
**Outputs:** List of followed organizers and users  
**Buttons:** "Unfollow", "View Profile"  
**Navigation:** To organizer or user profile  
**Validation:** None  
**API calls:** GET /user/dashboard/following  
**Database interaction:** UserFollows, OrganizerFollowers  
**Business rules:** Separate sections for organizers and users  
**Error handling:** None  
**Permissions:** Auth required  
**State management requirements:** Following list  
**Offline considerations:** Cache following list  
**Expected animations:** List animation  
**Loading states:** List skeleton  
**Empty states:** "You aren't following anyone yet"  

## Screen 14: User Dashboard - Notifications

**Screen Name:** Notifications  
**Purpose:** View all in-app notifications  
**Inputs:** None  
**Outputs:** List of notifications with title, message, time, type, action URL  
**Buttons:** "Mark as Read", "Mark All Read", tap to navigate to related content  
**Navigation:** To related event/ticket based on action URL  
**Validation:** None  
**API calls:** GET /user/dashboard/notifications, POST /dashboard/notifications/{notification}/read, POST /dashboard/notifications/read-all  
**Database interaction:** Notifications (by user, ordered by date)  
**Business rules:** Show unread count badge, mark as read on tap, sort by newest  
**Error handling:** None  
**Permissions:** Auth required  
**State management requirements:** Notifications list, unread count  
**Offline considerations:** Cache notifications  
**Expected animations:** Slide-to-mark-read, list item animation  
**Loading states:** List skeleton  
**Empty states:** "No notifications yet"  

## Screen 15: User Dashboard - Profile

**Screen Name:** My Profile  
**Purpose:** View and edit personal profile information  
**Inputs:** First name, last name, username, bio, profile picture  
**Outputs:** Profile preview  
**Buttons:** "Save Changes", "Change Photo"  
**Navigation:** To security settings  
**Validation:** Name required, username unique, email format, image type/size  
**API calls:** GET /user/dashboard/profile, PUT /user/dashboard/profile  
**Database interaction:** Users (update profile fields)  
**Business rules:** Username must be unique, profile pic stored in storage  
**Error handling:** Validation errors displayed inline  
**Permissions:** Auth required  
**State management requirements:** Form state, image picker  
**Offline considerations:** Queued profile update  
**Expected animations:** Image picker, form validation  
**Loading states:** Form skeleton  
**Empty states:** N/A  

## Screen 16: User Dashboard - Security

**Screen Name:** Security Settings  
**Purpose:** Change password, view account security info  
**Inputs:** Current password, new password, confirm password  
**Outputs:** Success message  
**Buttons:** "Update Password"  
**Navigation:** None  
**Validation:** Current password correct, new password min 8 chars, confirmation match  
**API calls:** GET /user/dashboard/security, PUT /user/dashboard/security  
**Database interaction:** Users (update password)  
**Business rules:** Password must be hashed, current password must match  
**Error handling:** Wrong current password, validation errors  
**Permissions:** Auth required  
**State management requirements:** Form state  
**Offline considerations:** N/A  
**Expected animations:** None  
**Loading states:** Button loading spinner  
**Empty states:** N/A  

## Screen 17: User Profile (Public)

**Screen Name:** User Profile (Public)  
**Purpose:** View another user's public profile  
**Inputs:** None  
**Outputs:** User info, bio, follower/following counts, user's trends, user's experiences  
**Buttons:** "Follow/Unfollow", "Message", "View Trends"  
**Navigation:** To user's trends, start conversation  
**Validation:** None  
**API calls:** GET /user/{user}, GET /api/users/{user}/experiences, POST /user/{user}/follow, DELETE /user/{user}/unfollow  
**Database interaction:** Users, UserFollows, Trends, Experiences  
**Business rules:** Show public profile only, respect privacy settings, show follow status  
**Error handling:** 404 if user not found  
**Permissions:** Public (viewing), auth required for follow/message  
**State management requirements:** User data, follow status, experiences  
**Offline considerations:** Cache user profile  
**Expected animations:** Profile fade-in  
**Loading states:** Profile skeleton  
**Empty states:** "No trends yet"  

## Screen 18: Organizer Profile (Public)

**Screen Name:** Organizer Profile  
**Purpose:** View organizer details and their events  
**Inputs:** None  
**Outputs:** Organizer info, description, social links, events list, follower count  
**Buttons:** "Follow/Unfollow", "View Event", "Website", social links  
**Navigation:** To event details, organizer website  
**Validation:** None  
**API calls:** GET /organizer/{id}, POST /organizer/{organizer}/follow  
**Database interaction:** Organizers, Events, OrganizerFollowers  
**Business rules:** Show only upcoming events, show follower count  
**Error handling:** 404 if organizer not found  
**Permissions:** Public (viewing), auth required for follow  
**State management requirements:** Organizer data, events, follow status  
**Offline considerations:** Cache organizer profile  
**Expected animations:** Profile fade-in  
**Loading states:** Profile skeleton  
**Empty states:** "No events yet"  

## Screen 19: Organizer Dashboard

**Screen Name:** Organizer Dashboard (Settings)  
**Purpose:** Manage organizer profile, branding, payout info, team  
**Inputs:** Business name, email, website, description, social links, logo, payout info, branding  
**Outputs:** Organizer profile preview  
**Buttons:** "Save Settings", "Add Team Member"  
**Navigation:** To analytics, events, payouts  
**Validation:** Business email format, website URL, valid payout info  
**API calls:** GET /dashboard/organizer/settings, POST /dashboard/organizer/settings, POST /dashboard/organizer/team, PUT /dashboard/organizer/team/{member}, DELETE /dashboard/organizer/team/{member}  
**Database interaction:** Organizers (update settings), OrganizerMembers (team)  
**Business rules:** Only owner can manage team, validate payout info  
**Error handling:** Validation errors  
**Permissions:** Auth required, organizer owner/admin  
**State management requirements:** Form state, team members list  
**Offline considerations:** Queue settings update  
**Expected animations:** Form sections, team member list  
**Loading states:** Form skeleton  
**Empty states:** "No team members yet"  

## Screen 20: Organizer Analytics

**Screen Name:** Organizer Analytics  
**Purpose:** View sales data, revenue, event performance, promo codes  
**Inputs:** Date range filter (optional)  
**Outputs:** Charts/graphs for sales, revenue, tickets sold, popular events, promo code usage  
**Buttons:** "Create Promo Code", "Toggle Promo", "Request Payout"  
**Navigation:** To payout history, event details  
**Validation:** None  
**API calls:** GET /organizer/analytics, POST /organizer/promo/store, POST /organizer/promo/{promoCode}/toggle, GET /organizer/payouts, POST /organizer/payouts/request  
**Database interaction:** TicketPurchases (aggregated), Events, PromoCodes, PayoutRequests  
**Business rules:** Calculate total revenue, available balance, fees deducted  
**Error handling:** Graceful if no data  
**Permissions:** Auth required, organizer owner/admin  
**State management requirements:** Analytics data, chart state, promo codes list  
**Offline considerations:** Cache analytics data  
**Expected animations:** Chart animations, number counters  
**Loading states:** Chart skeletons  
**Empty states:** "No sales data yet. Create your first event!"  

## Screen 21: Organizer Event Management

**Screen Name:** My Events (Organizer)  
**Purpose:** View and manage organizer's events  
**Inputs:** None  
**Outputs:** List of events with status, sales, revenue  
**Buttons:** "Create Event", "Edit", "Delete", "Boost", "View"  
**Navigation:** To create/edit event, event details, boost page  
**Validation:** None  
**API calls:** GET /user/dashboard/events, PUT /events/{event}, DELETE /events/{event}  
**Database interaction:** Events (by organizer), TicketPurchases (aggregated)  
**Business rules:** Show all events (past and upcoming), show sales count per event  
**Error handling:** None  
**Permissions:** Auth required, organizer owner/admin/editor  
**State management requirements:** Events list, loading state  
**Offline considerations:** Cache events list  
**Expected animations:** List animation  
**Loading states:** List skeleton  
**Empty states:** "You haven't created any events yet. Create your first event!"  

## Screen 22: Create/Edit Event

**Screen Name:** Create/Edit Event  
**Purpose:** Create a new event or edit existing one  
**Inputs:** Event name, category, location, venue, date, start/end time, description, ticket instructions, media (up to 5), ticket types (Regular/VIP/VVIP price and quantity)  
**Outputs:** Event preview  
**Buttons:** "Save Event", "Cancel"  
**Navigation:** Back to events list  
**Validation:** Required fields (name, category, location, venue, date, start/end time), media type/size (max 50MB), end time after start time  
**API calls:** POST /events/store, PUT /events/{event}, GET /events/create  
**Database interaction:** Events (create/update), EventMedia (create/delete)  
**Business rules:** Must have organizer profile, media stored in storage, video dimensions extracted via FFmpeg  
**Error handling:** Validation errors, organizer required error  
**Permissions:** Auth required, organizer owner/admin/editor  
**State management requirements:** Form state, media picker, ticket types array  
**Offline considerations:** Queue event creation for when online  
**Expected animations:** Form sections, media preview  
**Loading states:** Form skeleton, upload progress  
**Empty states:** N/A  

## Screen 23: Event Boost

**Screen Name:** Boost Event  
**Purpose:** Promote an event for higher visibility (paid)  
**Inputs:** Boost plan selection  
**Outputs:** Boost pricing, duration, effect  
**Buttons:** "Select Plan", "Proceed to Payment"  
**Navigation:** To payment for boost  
**Validation:** None  
**API calls:** GET /dashboard/events/{event}/boost/select, POST /dashboard/events/{event}/boost/init, GET /boost/callback  
**Database interaction:** Events (update is_boosted, boosted_until)  
**Business rules:** Boost is paid, temporary, increases visibility score  
**Error handling:** Payment failure  
**Permissions:** Auth required, organizer owner/admin  
**State management requirements:** Boost plan selection, payment state  
**Offline considerations:** N/A  
**Expected animations:** Plan selection cards  
**Loading states:** Processing payment  
**Empty states:** N/A  

## Screen 24: Trends Feed

**Screen Name:** Trends  
**Purpose:** Social feed showing trending posts  
**Inputs:** None  
**Outputs:** Feed of trend posts with images/videos, likes count, comments  
**Buttons:** "Like", "Comment", "Share", "Create Trend"  
**Navigation:** To trend detail, user profile, event link  
**Validation:** None  
**API calls:** GET /trends, POST /trends/{trend}/like, POST /trends/{trend}/comment, POST /trends/comment/{comment}/like, DELETE /trends/comment/{comment}  
**Database interaction:** Trends (with likes, comments, media, user), sorted by trending score  
**Business rules:** Sort by likes + recency + boost, sponsored posts prioritized, editor's picks highlighted  
**Error handling:** None  
**Permissions:** Public viewing, auth required for interaction  
**State management requirements:** Trends feed, liked state, comments  
**Offline considerations:** Cache feed, queue likes/comments  
**Expected animations:** Feed card animation, like heart animation  
**Loading states:** Feed skeleton  
**Empty states:** "No trends yet. Be the first to post!"  

## Screen 25: Create Trend

**Screen Name:** Create Trend Post  
**Purpose:** Create a new trend post  
**Inputs:** Title, body (text), image/video (optional), link to event (optional), interest tags, location  
**Outputs:** New trend post  
**Buttons:** "Post", "Cancel"  
**Navigation:** Back to trends feed  
**Validation:** Title required, body required, media type/size (max 50MB), max 5 media files  
**API calls:** POST /trends, GET /events/search (for event linking)  
**Database interaction:** Trends (create), TrendMedia (create)  
**Business rules:** Can link to existing event, media stored in storage  
**Error handling:** Validation errors  
**Permissions:** Auth required  
**State management requirements:** Form state, media picker, event search  
**Offline considerations:** Queue trend creation for when online  
**Expected animations:** Media preview, form transitions  
**Loading states:** Post upload progress  
**Empty states:** N/A  

## Screen 26: Real-Time Messaging

**Screen Name:** Messages  
**Purpose:** View conversations and send/receive messages  
**Inputs:** Message text, image/file attachment, location, emoji reaction  
**Outputs:** Conversation list, message thread with delivery status  
**Buttons:** "Send", "Attach File", "Share Location", "Share Event", "React", "Reply"  
**Navigation:** To conversation, user profile, attachment view  
**Validation:** Message body required if no attachment  
**API calls:** Multiple endpoints for conversations, messages, attachments, reactions  
**Database interaction:** Conversations, Messages, MessageAttachments, MessageReads, MessageDeliveries, MessageReactions  
**Business rules:** Real-time delivery via WebSocket/Realtime, delivery receipts, read receipts, message reactions, attachment handling  
**Error handling:** Failed message send with retry, offline message queue  
**Permissions:** Auth required, conversation participant only  
**State management requirements:** Conversations list, messages per conversation, input state, attachment state  
**Offline considerations:** Queue messages offline, sync when online, optimistic UI updates  
**Expected animations:** Message bubble slide-in, typing indicator, delivery status icons  
**Loading states:** Message history loading  
**Empty states:** "No conversations yet. Start chatting!"  

## Screen 27: Admin Dashboard

**Screen Name:** Admin Dashboard  
**Purpose:** Platform administration overview  
**Inputs:** None  
**Outputs:** Platform metrics (total users, organizers, events, revenue)  
**Buttons:** Navigate to management sections  
**Navigation:** To users, organizers, events, finance, FAQs, reviews, trends, payouts, promos, payment flags  
**Validation:** None  
**API calls:** GET /admin  
**Database interaction:** Aggregated counts from Users, Organizers, Events, TicketPurchases  
**Business rules:** Admin only access  
**Error handling:** 403 if not admin  
**Permissions:** Auth required, admin role  
**State management requirements:** Metrics data  
**Offline considerations:** Cache metrics  
**Expected animations:** Number counters, chart animations  
**Loading states:** Metric skeletons  
**Empty states:** N/A  

## Screen 28: Admin Management Pages

**Screen Name:** Admin Management (Users, Organizers, Events, etc.)  
**Purpose:** Manage specific entities (users, organizers, events, FAQs, reviews, trends, payouts, promos, payment flags)  
**Inputs:** Search, filters, action forms  
**Outputs:** Lists of entities with action buttons  
**Buttons:** "Delete", "Verify", "Edit", "Toggle Editor's Pick", "Update Status"  
**Navigation:** To detail views  
**Validation:** Confirm delete actions  
**API calls:** Various admin routes  
**Database interaction:** CRUD operations on respective entities  
**Business rules:** Admin only, soft delete where applicable  
**Error handling:** Confirmation dialogs  
**Permissions:** Auth required, admin role  
**State management requirements:** Lists, search, pagination  
**Offline considerations:** Cache lists  
**Expected animations:** List animations, confirmation dialogs  
**Loading states:** List skeletons  
**Empty states:** "No data found"  

## Screen 29: Experience/Stories

**Screen Name:** Experiences  
**Purpose:** View and create ephemeral "stories" (24h expiry)  
**Inputs:** Image/video media, caption  
**Outputs:** Story viewer with progress bar  
**Buttons:** "Create Story", "View Story", "Next", "Previous"  
**Navigation:** Through story list, to user profile  
**Validation:** Media required, max 24h expiry  
**API calls:** POST /user/dashboard/experiences, DELETE /user/dashboard/experiences/{experience}, POST /experiences/{experience}/view  
**Database interaction:** Experiences (create, delete), ExperienceViews (track views)  
**Business rules:** Expire after 24h, track views, show in a horizontal strip at top  
**Error handling:** None  
**Permissions:** Auth required  
**State management requirements:** Experiences list, current story index, viewed state  
**Offline considerations:** Cache experiences, queue creation  
**Expected animations:** Story progress bar, swipe between stories, fade transitions  
**Loading states:** Story loading  
**Empty states:** "No stories from people you follow"  

## Screen 30: Discovery Page

**Screen Name:** Discover  
**Purpose:** Curated event discovery with recommendations  
**Inputs:** None  
**Outputs:** Curated event collections, recommended events  
**Buttons:** "View Event"  
**Navigation:** To event details  
**Validation:** None  
**API calls:** GET /discover  
**Database interaction:** Events (curated selection)  
**Business rules:** Show boosted events, trending events, editor's picks  
**Error handling:** None  
**Permissions:** Public  
**State management requirements:** Discovery data  
**Offline considerations:** Cache discovery data  
**Expected animations:** Section animations  
**Loading states:** Section skeletons  
**Empty states:** "Nothing to discover yet"  

---

# 9. DATABASE DOCUMENTATION

## Table: users

**Purpose:** Store registered user accounts and authentication data  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| first_name | VARCHAR(255) | NOT NULL | User's first name |
| last_name | VARCHAR(255) | NOT NULL | User's last name |
| email | VARCHAR(255) | UNIQUE, NOT NULL | User's email address |
| email_verified_at | TIMESTAMP | NULLABLE | Email verification timestamp |
| password | VARCHAR(255) | NOT NULL | Hashed password |
| remember_token | VARCHAR(100) | NULLABLE | Remember me token |
| username | VARCHAR(255) | NULLABLE, UNIQUE | Display username |
| is_admin | TINYINT(1) | DEFAULT 0 | Admin flag |
| google_id | VARCHAR(255) | NULLABLE | Google OAuth ID |
| avatar | VARCHAR(255) | NULLABLE | Google avatar URL |
| profile_pic | VARCHAR(255) | NULLABLE | Uploaded profile picture |
| bio | TEXT | NULLABLE | User biography |
| dm_privacy_mode | TINYINT(1) | DEFAULT 0 | DM privacy setting |
| status | VARCHAR(50) | NULLABLE | Account status |
| last_seen_at | DATETIME | NULLABLE | Last activity timestamp |
| created_at | TIMESTAMP | NULLABLE | Record creation time |
| updated_at | TIMESTAMP | NULLABLE | Record update time |

**Relationships:**
- Has many Likes, SavedEvents, Trends, TicketPurchases, Purchases, Notifications, Experiences, EventComments, TrendComments, UserFollows (as follower/following)
- Has one Organizer
- Belongs to many Organizers (through OrganizerFollowers)
- Belongs to many Users (through UserFollows as blocked/blockedBy)
- Has many Conversations (through ConversationParticipant)
- Has many Messages

**Indexes:** PK on id, UNIQUE on email, UNIQUE on username, FK on google_id

## Table: organizers

**Purpose:** Store organizer/business profiles  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| user_id | BIGINT UNSIGNED | FK → users.id | Owner user |
| business_name | VARCHAR(255) | NOT NULL | Business name |
| business_email | VARCHAR(255) | NULLABLE | Business email |
| business_website | VARCHAR(255) | NULLABLE | Business website URL |
| organizer_image | VARCHAR(255) | NULLABLE | Logo/image |
| tier | VARCHAR(50) | DEFAULT 'free' | Organizer tier (free/pro/elite) |
| payout_mobile_money_number | VARCHAR(255) | NULLABLE | Mobile money number |
| payout_bank_name | VARCHAR(255) | NULLABLE | Bank name |
| payout_account_number | VARCHAR(255) | NULLABLE | Bank account number |
| payout_account_name | VARCHAR(255) | NULLABLE | Bank account name |
| authorized_emails | TEXT | NULLABLE | Authorized notification emails |
| contact_email | VARCHAR(255) | NULLABLE | Public contact email |
| contact_number | VARCHAR(255) | NULLABLE | Public contact number |
| show_logo_in_ticket | TINYINT(1) | DEFAULT 0 | Show logo on tickets |
| description | TEXT | NULLABLE | Organizer description |
| facebook_url | VARCHAR(255) | NULLABLE | Facebook page URL |
| instagram_url | VARCHAR(255) | NULLABLE | Instagram URL |
| twitter_url | VARCHAR(255) | NULLABLE | Twitter/X URL |
| linkedin_url | VARCHAR(255) | NULLABLE | LinkedIn URL |
| ticket_instructions | TEXT | NULLABLE | Default ticket instructions |
| payout_frequency | VARCHAR(50) | NULLABLE | Payout schedule |
| tax_id | VARCHAR(255) | NULLABLE | Tax identification |
| google_analytics_id | VARCHAR(255) | NULLABLE | Google Analytics ID |
| facebook_pixel_id | VARCHAR(255) | NULLABLE | Facebook Pixel ID |
| is_verified | TINYINT(1) | DEFAULT 0 | Verification status |
| ticket_custom_background | VARCHAR(255) | NULLABLE | Custom ticket background |
| ticket_custom_logo | VARCHAR(255) | NULLABLE | Custom ticket logo |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to User (owner)
- Has many Events
- Has many PayoutRequests
- Has many PromoCodes
- Has many OrganizerMembers
- Belongs to many Users (followers through OrganizerFollowers)

**Indexes:** PK on id, FK on user_id

## Table: events

**Purpose:** Store event listings created by organizers  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| event_name | VARCHAR(255) | NOT NULL | Event title |
| category | VARCHAR(255) | NULLABLE | Event category |
| organizer_id | BIGINT UNSIGNED | FK → organizers.id | Creator organizer |
| location | VARCHAR(255) | NOT NULL | Event location |
| venue | VARCHAR(255) | NULLABLE | Venue name |
| event_date | DATE | NULLABLE | Event date |
| start_time | TIME | NULLABLE | Start time |
| end_time | TIME | NULLABLE | End time |
| description | TEXT | NULLABLE | Event description |
| ticket_instructions | VARCHAR(1000) | NULLABLE | Ticket instructions |
| event_image | VARCHAR(255) | NULLABLE | Main event image |
| regular_price | DECIMAL(10,2) | NULLABLE | Regular ticket price |
| regular_quantity | INT | NULLABLE | Regular ticket count |
| vip_price | DECIMAL(10,2) | NULLABLE | VIP ticket price |
| vip_quantity | INT | NULLABLE | VIP ticket count |
| vvip_price | DECIMAL(10,2) | NULLABLE | VVIP ticket price |
| vvip_quantity | INT | NULLABLE | VVIP ticket count |
| is_boosted | TINYINT(1) | DEFAULT 0 | Boosted for visibility |
| boosted_until | DATETIME | NULLABLE | Boost expiration |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Organizer
- Has many Likes, EventComments, EventMedia, EventViews, Tickets, TicketPurchases, Trends, Waitlist
- Belongs to many Users (saved through SavedEvents)

**Indexes:** PK on id, FK on organizer_id, INDEX on category, INDEX on event_date

## Table: ticket_purchases

**Purpose:** Store ticket purchase transactions  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| user_id | BIGINT UNSIGNED | FK → users.id, NULLABLE | Purchaser |
| event_id | BIGINT UNSIGNED | FK → events.id | Event |
| ticket_type | VARCHAR(50) | NULLABLE | Primary ticket type |
| quantity | INT | NOT NULL | Total quantity |
| total | DECIMAL(10,2) | NOT NULL | Total charged amount |
| base_total | DECIMAL(10,2) | NULLABLE | Base price before fees |
| service_fee | DECIMAL(10,2) | NULLABLE | Platform service fee |
| platform_fee_percent | DECIMAL(8,4) | NULLABLE | Fee percentage |
| total_base | DECIMAL(10,2) | NULLABLE | Total in base currency |
| currency | VARCHAR(10) | NULLABLE | Payment currency |
| base_currency | VARCHAR(10) | NULLABLE | Base currency |
| fx_rate | DECIMAL(15,6) | NULLABLE | Exchange rate used |
| fx_source | VARCHAR(50) | NULLABLE | FX provider |
| fx_at | DATETIME | NULLABLE | FX timestamp |
| phone | VARCHAR(255) | NULLABLE | Buyer phone |
| payment_method | VARCHAR(50) | NULLABLE | Payment method |
| flw_ref | VARCHAR(255) | NULLABLE | Flutterwave reference |
| reference_id | VARCHAR(255) | NULLABLE | Platform reference |
| external_id | VARCHAR(255) | NULLABLE | External payment ID |
| status | VARCHAR(50) | DEFAULT 'pending' | pending/paid/failed |
| paid_at | DATETIME | NULLABLE | Payment timestamp |
| promo_code_id | BIGINT UNSIGNED | FK → promo_codes.id, NULLABLE | Applied promo |
| promo_redeemed | TINYINT(1) | DEFAULT 0 | Promo used flag |
| ticket_breakdown | JSON | NULLABLE | Detailed ticket breakdown |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to User
- Belongs to Event
- Has many Tickets
- Has many PaymentFlags

**Indexes:** PK on id, FK on user_id, FK on event_id, FK on promo_code_id, INDEX on status, INDEX on external_id

## Table: tickets

**Purpose:** Store individual tickets generated from purchases  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| ticket_purchase_id | BIGINT UNSIGNED | FK → ticket_purchases.id | Source purchase |
| event_id | BIGINT UNSIGNED | FK → events.id | Event |
| ticket_code | VARCHAR(255) | UNIQUE, NOT NULL | Unique ticket code |
| ticket_type | VARCHAR(50) | NULLABLE | Regular/VIP/VVIP |
| quantity | INT | DEFAULT 1 | Quantity (usually 1) |
| qr_code_path | VARCHAR(255) | NULLABLE | QR code image path |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to TicketPurchase
- Belongs to Event
- Has many TicketTransfers

**Indexes:** PK on id, UNIQUE on ticket_code, FK on ticket_purchase_id, FK on event_id

## Table: ticket_transfers

**Purpose:** Store ticket transfer requests  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| ticket_id | BIGINT UNSIGNED | FK → tickets.id | Ticket being transferred |
| sender_id | BIGINT UNSIGNED | FK → users.id | Current owner |
| recipient_email | VARCHAR(255) | NOT NULL | Recipient's email |
| status | VARCHAR(50) | DEFAULT 'pending' | pending/accepted/rejected/cancelled |
| token | VARCHAR(255) | UNIQUE, NOT NULL | Transfer verification token |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Ticket
- Belongs to User (sender)

**Indexes:** PK on id, UNIQUE on token, FK on ticket_id, FK on sender_id

## Table: trends

**Purpose:** Store social feed posts (Trends)  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| user_id | BIGINT UNSIGNED | FK → users.id | Author |
| event_id | BIGINT UNSIGNED | FK → events.id, NULLABLE | Linked event |
| title | VARCHAR(255) | NOT NULL | Post title |
| body | TEXT | NOT NULL | Post content |
| image | VARCHAR(255) | NULLABLE | Legacy image path |
| is_sponsored | TINYINT(1) | DEFAULT 0 | Sponsored content |
| boost_level | INT | DEFAULT 0 | Boost level (0-3) |
| boost_expires_at | DATETIME | NULLABLE | Boost expiration |
| location | VARCHAR(255) | NULLABLE | Location tag |
| interest_tags | JSON | NULLABLE | Array of interest tags |
| is_editors_pick | TINYINT(1) | DEFAULT 0 | Editor's pick |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to User
- Belongs to Event (optional)
- Has many TrendLikes, TrendComments, TrendMedia

**Indexes:** PK on id, FK on user_id, FK on event_id, INDEX on is_sponsored, INDEX on is_editors_pick

## Table: trend_likes

**Purpose:** Store likes on trend posts  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| trend_id | BIGINT UNSIGNED | FK → trends.id | Trend being liked |
| user_id | BIGINT UNSIGNED | FK → users.id | User who liked |
| created_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Trend
- Belongs to User

**Indexes:** PK on id, UNIQUE (trend_id, user_id), FK on trend_id, FK on user_id

## Table: trend_comments

**Purpose:** Store comments on trend posts  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| trend_id | BIGINT UNSIGNED | FK → trends.id | Trend |
| user_id | BIGINT UNSIGNED | FK → users.id | Commenter |
| parent_id | BIGINT UNSIGNED | FK → trend_comments.id, NULLABLE | Parent comment (for replies) |
| comment | TEXT | NOT NULL | Comment text |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Trend, User
- Has many TrendCommentLikes
- Has many replies (self-referencing via parent_id)

**Indexes:** PK on id, FK on trend_id, FK on user_id, FK on parent_id

## Table: likes

**Purpose:** Store likes on events  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| event_id | BIGINT UNSIGNED | FK → events.id | Event |
| user_id | BIGINT UNSIGNED | FK → users.id | User |
| created_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Event, User

**Indexes:** PK on id, UNIQUE (event_id, user_id), FK on event_id, FK on user_id

## Table: saved_events

**Purpose:** Store user's saved/bookmarked events  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| event_id | BIGINT UNSIGNED | FK → events.id | Event |
| user_id | BIGINT UNSIGNED | FK → users.id | User |
| created_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Event, User

**Indexes:** PK on id, UNIQUE (event_id, user_id), FK on event_id, FK on user_id

## Table: event_comments

**Purpose:** Store comments on events  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| event_id | BIGINT UNSIGNED | FK → events.id | Event |
| user_id | BIGINT UNSIGNED | FK → users.id | Commenter |
| parent_id | BIGINT UNSIGNED | FK → event_comments.id, NULLABLE | Parent (for replies) |
| comment | TEXT | NOT NULL | Comment text |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Event, User
- Has many EventCommentLikes
- Has many replies

**Indexes:** PK on id, FK on event_id, FK on user_id, FK on parent_id

## Table: event_media

**Purpose:** Store media files (images/videos) for events  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| event_id | BIGINT UNSIGNED | FK → events.id | Event |
| path | VARCHAR(255) | NOT NULL | File path |
| type | VARCHAR(50) | NOT NULL | image or video |
| order | INT | DEFAULT 0 | Display order |
| width | INT | NULLABLE | Image/video width |
| height | INT | NULLABLE | Image/video height |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Event

**Indexes:** PK on id, FK on event_id, INDEX on order

## Table: event_views

**Purpose:** Track event views for analytics  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| event_id | BIGINT UNSIGNED | FK → events.id | Event |
| ip_address | VARCHAR(45) | NULLABLE | Viewer IP |
| created_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Event

**Indexes:** PK on id, FK on event_id

## Table: event_comment_likes

**Purpose:** Store likes on event comments  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| event_comment_id | BIGINT UNSIGNED | FK → event_comments.id | Comment |
| user_id | BIGINT UNSIGNED | FK → users.id | User |
| created_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to EventComment, User

**Indexes:** PK on id, UNIQUE (event_comment_id, user_id)

## Table: trend_media

**Purpose:** Store media files for trend posts  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| trend_id | BIGINT UNSIGNED | FK → trends.id | Trend |
| path | VARCHAR(255) | NOT NULL | File path |
| type | VARCHAR(50) | NOT NULL | image or video |
| order | INT | DEFAULT 0 | Display order |
| width | INT | NULLABLE | Width |
| height | INT | NULLABLE | Height |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Trend

## Table: conversations

**Purpose:** Store messaging conversations  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| is_group | TINYINT(1) | DEFAULT 0 | Group chat flag |
| name | VARCHAR(255) | NULLABLE | Group name |
| event_id | BIGINT UNSIGNED | FK → events.id, NULLABLE | Linked event |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Event (optional)
- Has many ConversationParticipants
- Has many Messages

## Table: conversation_participants

**Purpose:** Store conversation members  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| conversation_id | BIGINT UNSIGNED | FK → conversations.id | Conversation |
| user_id | BIGINT UNSIGNED | FK → users.id | Participant |
| role | VARCHAR(50) | NULLABLE | Member role |
| cleared_at | DATETIME | NULLABLE | Cleared history |
| deleted_at | DATETIME | NULLABLE | Soft delete |
| muted_until | DATETIME | NULLABLE | Mute expiration |
| archived_at | DATETIME | NULLABLE | Archive timestamp |
| pinned_at | DATETIME | NULLABLE | Pin timestamp |
| last_delivered_at | DATETIME | NULLABLE | Last delivery |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Conversation, User

## Table: messages

**Purpose:** Store chat messages  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| conversation_id | BIGINT UNSIGNED | FK → conversations.id | Conversation |
| sender_id | BIGINT UNSIGNED | FK → users.id | Sender |
| body | TEXT | NULLABLE | Message text |
| type | VARCHAR(50) | DEFAULT 'text' | text/image/file/location/event |
| event_id | BIGINT UNSIGNED | FK → events.id, NULLABLE | Shared event |
| reply_to_id | BIGINT UNSIGNED | FK → messages.id, NULLABLE | Reply reference |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Conversation, User (sender), Event (optional)
- Has many MessageAttachments, MessageReads, MessageDeliveries, MessageReactions
- Belongs to Message (reply_to)

## Table: message_attachments

**Purpose:** Store message file attachments  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| message_id | BIGINT UNSIGNED | FK → messages.id | Message |
| path | VARCHAR(255) | NOT NULL | File path |
| type | VARCHAR(50) | NOT NULL | File type |
| size | INT | NULLABLE | File size |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Message

## Table: message_reads

**Purpose:** Track message read receipts  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| message_id | BIGINT UNSIGNED | FK → messages.id | Message |
| user_id | BIGINT UNSIGNED | FK → users.id | Reader |
| read_at | DATETIME | NOT NULL | Read timestamp |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

## Table: message_deliveries

**Purpose:** Track message delivery receipts  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| message_id | BIGINT UNSIGNED | FK → messages.id | Message |
| user_id | BIGINT UNSIGNED | FK → users.id | Recipient |
| delivered_at | DATETIME | NOT NULL | Delivery timestamp |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

## Table: message_reactions

**Purpose:** Store emoji reactions on messages  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| message_id | BIGINT UNSIGNED | FK → messages.id | Message |
| user_id | BIGINT UNSIGNED | FK → users.id | User |
| emoji | VARCHAR(50) | NOT NULL | Emoji character |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

## Table: notifications

**Purpose:** Store in-app notifications  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| user_id | BIGINT UNSIGNED | FK → users.id | Recipient |
| title | VARCHAR(255) | NOT NULL | Notification title |
| message | TEXT | NOT NULL | Notification body |
| type | VARCHAR(50) | DEFAULT 'info' | info/success/warning |
| related_id | BIGINT UNSIGNED | NULLABLE | Polymorphic related ID |
| related_type | VARCHAR(255) | NULLABLE | Polymorphic related type |
| action_url | VARCHAR(255) | NULLABLE | Deep link URL |
| read_at | DATETIME | NULLABLE | Read timestamp |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to User
- Polymorphic (related_id, related_type)

## Table: promo_codes

**Purpose:** Store discount promo codes  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| code | VARCHAR(255) | NOT NULL | Promo code string |
| discount_type | VARCHAR(50) | NOT NULL | percentage or fixed |
| discount_amount | DECIMAL(10,2) | NOT NULL | Discount value |
| event_id | BIGINT UNSIGNED | FK → events.id, NULLABLE | Event-specific |
| organizer_id | BIGINT UNSIGNED | FK → organizers.id | Organizer |
| usage_limit | INT | NULLABLE | Max uses |
| used_count | INT | DEFAULT 0 | Current uses |
| expires_at | DATETIME | NULLABLE | Expiration |
| status | TINYINT(1) | DEFAULT 1 | Active/inactive |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Organizer, Event (optional)

## Table: payout_requests

**Purpose:** Store organizer payout requests  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| organizer_id | BIGINT UNSIGNED | FK → organizers.id | Organizer |
| amount | DECIMAL(10,2) | NOT NULL | Requested amount |
| status | VARCHAR(50) | DEFAULT 'pending' | pending/processing/completed/rejected |
| notes | TEXT | NULLABLE | Admin notes |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Organizer

## Table: payment_flags

**Purpose:** Store payment dispute/flag records  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| ticket_purchase_id | BIGINT UNSIGNED | FK → ticket_purchases.id | Purchase |
| reason | TEXT | NOT NULL | Flag reason |
| status | VARCHAR(50) | DEFAULT 'open' | open/resolved |
| resolved_at | DATETIME | NULLABLE | Resolution time |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to TicketPurchase

## Table: experiences

**Purpose:** Store ephemeral user stories (24h expiry)  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| user_id | BIGINT UNSIGNED | FK → users.id | Creator |
| media_path | VARCHAR(255) | NOT NULL | Media file path |
| media_type | VARCHAR(50) | NOT NULL | image or video |
| caption | TEXT | NULLABLE | Caption |
| expires_at | DATETIME | NOT NULL | Expiry time |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to User
- Has many ExperienceViews

## Table: experience_views

**Purpose:** Track who viewed experiences  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| experience_id | BIGINT UNSIGNED | FK → experiences.id | Experience |
| user_id | BIGINT UNSIGNED | FK → users.id | Viewer |
| created_at | TIMESTAMP | NULLABLE | |

## Table: user_follows

**Purpose:** Store user-to-user following relationships  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| follower_id | BIGINT UNSIGNED | FK → users.id | Follower |
| following_id | BIGINT UNSIGNED | FK → users.id | Following |
| created_at | TIMESTAMP | NULLABLE | |

**Indexes:** UNIQUE (follower_id, following_id)

## Table: organizer_followers

**Purpose:** Store user-to-organizer following relationships  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| organizer_id | BIGINT UNSIGNED | FK → organizers.id | Organizer |
| user_id | BIGINT UNSIGNED | FK → users.id | Follower |
| created_at | TIMESTAMP | NULLABLE | |

**Indexes:** UNIQUE (organizer_id, user_id)

## Table: organizer_members

**Purpose:** Store organizer team members with roles  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| organizer_id | BIGINT UNSIGNED | FK → organizers.id | Organizer |
| user_id | BIGINT UNSIGNED | FK → users.id | Member |
| role | VARCHAR(50) | DEFAULT 'viewer' | owner/admin/editor/viewer |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Organizer, User

## Table: waitlists

**Purpose:** Store event waitlist entries (for sold-out events)  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| event_id | BIGINT UNSIGNED | FK → events.id | Event |
| user_id | BIGINT UNSIGNED | FK → users.id | User |
| created_at | TIMESTAMP | NULLABLE | |

**Relationships:**
- Belongs to Event, User

## Table: reviews

**Purpose:** Store event reviews  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| user_id | BIGINT UNSIGNED | FK → users.id | Reviewer |
| event_id | BIGINT UNSIGNED | FK → events.id, NULLABLE | Event |
| rating | INT | NULLABLE | Rating (1-5) |
| comment | TEXT | NULLABLE | Review text |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

## Table: contacts

**Purpose:** Store contact form submissions  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| name | VARCHAR(255) | NOT NULL | Sender name |
| email | VARCHAR(255) | NOT NULL | Sender email |
| phone | VARCHAR(255) | NULLABLE | Sender phone |
| message | TEXT | NOT NULL | Message |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

## Table: faqs

**Purpose:** Store FAQ entries  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| question | VARCHAR(255) | NOT NULL | FAQ question |
| answer | TEXT | NOT NULL | FAQ answer |
| order | INT | DEFAULT 0 | Display order |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

## Table: newsletter_subscriptions

**Purpose:** Store newsletter subscribers  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| email | VARCHAR(255) | UNIQUE, NOT NULL | Subscriber email |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

## Table: user_blocks

**Purpose:** Store user block relationships (pivot table)  
**Columns:**

| Column | Type | Constraints | Description |
|--------|------|-------------|-------------|
| id | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Primary key |
| blocker_id | BIGINT UNSIGNED | FK → users.id | Who blocked |
| blocked_id | BIGINT UNSIGNED | FK → users.id | Who is blocked |
| created_at | TIMESTAMP | NULLABLE | |
| updated_at | TIMESTAMP | NULLABLE | |

## Additional Tables (from migrations)

**Cache table:** `cache` (key, value, expiration)  
**Jobs table:** `jobs` (queue, payload, attempts, etc.)  
**Sessions table:** `sessions` (id, user_id, ip_address, user_agent, payload, last_activity)  
**Password reset tokens:** `password_reset_tokens` (email, token, created_at)  

---

# 10. API DOCUMENTATION

## Complete API Endpoint Reference

### Public Endpoints (No Auth Required)

| Method | Route | Purpose | Controller | Rate Limit |
|--------|-------|---------|------------|------------|
| GET | / | Homepage | HomeController@index | - |
| GET | /events | Event listing | EventsController@index | - |
| GET | /events/{id} | Event detail | EventsController@singleEvent | - |
| GET | /events/by-date | Events by date range | EventsController@eventsByDate | - |
| GET | /by-date | Events by date type | EventsController@byDate | - |
| GET | /categories/{category} | Events by category | EventsController@categoryPage | - |
| GET | /trends | Trends feed | TrendsController@index | - |
| GET | /trends/{trend} | Trend detail | TrendsController@show | - |
| GET | /organizers | Organizer listing | OrganizersController@index | - |
| GET | /organizer/{id} | Organizer detail | OrganizersController@show | - |
| GET | /discover | Discovery page | DiscoveryController@index | - |
| GET | /contact | Contact form | ContactController@index | - |
| POST | /contact | Submit contact | ContactController@submit | - |
| GET | /tags/{tag} | Tag page | TagController@show | - |
| GET | /user/{user} | User profile | UserController@show | - |
| GET | /u/{username} | User by username | UserController@showByUsername | - |
| GET | /terms | Terms page | Static view | - |
| GET | /privacy | Privacy page | Static view | - |
| GET | /payment-policy | Payment policy | Static view | - |
| POST | /newsletter/subscribe | Subscribe | NewsletterController@subscribe | - |
| POST | /newsletter/unsubscribe/{email} | Unsubscribe | NewsletterController@unsubscribe | - |
| GET | /api/locations/autocomplete | Location search | GeocodeController@autocomplete | 60/1min |
| GET | /ticket/{code} | Ticket by code | TicketController@show | - |
| GET | /ticket/{code}/download | Download PDF | TicketController@download | - |
| GET | /ticket/transfer/accept/{token} | Accept transfer | TicketController@processTransfer | - |
| GET | /ticket/view/{purchase} | View purchase | TicketController@viewPurchase | - |

### Guest Auth Endpoints

| Method | Route | Purpose | Controller |
|--------|-------|---------|------------|
| GET | /login | Login page | AuthController@showLogin |
| POST | /login | Login action | AuthController@login |
| GET | /signup | Signup page | AuthController@showSignup |
| POST | /signup | Signup action | AuthController@signup |
| GET | /auth/google | Google OAuth redirect | SocialAuthController@redirectToGoogle |
| GET | /auth/google/callback | Google OAuth callback | SocialAuthController@handleGoogleCallback |
| GET | /forgot-password | Forgot password form | ForgotPasswordController@showLinkRequestForm |
| POST | /forgot-password | Send reset link | ForgotPasswordController@sendResetLinkEmail |
| GET | /reset-password/{token} | Reset password form | ForgotPasswordController@showResetForm |
| POST | /reset-password | Reset password | ForgotPasswordController@reset |
| GET | /verify-email | Verify notice | VerificationController@notice |
| GET | /verify-email/{id}/{hash} | Verify email | VerificationController@verify |
| POST | /email/verification-notification | Resend verification | VerificationController@resend |
| POST | /logout | Logout | AuthController@logout |

### Authenticated User Endpoints (Auth + Email Verified Required)

| Method | Route | Purpose | Controller |
|--------|-------|---------|------------|
| GET | /user/dashboard | Dashboard overview | DashboardController@overview |
| GET | /user/dashboard/profile | Profile page | DashboardController@profile |
| PUT | /user/dashboard/profile | Update profile | DashboardController@updateProfile |
| GET | /user/dashboard/security | Security page | DashboardController@security |
| PUT | /user/dashboard/security | Update password | DashboardController@updatePassword |
| GET | /user/dashboard/events | My events | DashboardController@events |
| GET | /user/dashboard/trends | My trends | DashboardController@trends |
| GET | /user/dashboard/tickets | My tickets | DashboardController@myTickets |
| GET | /user/dashboard/orders | Order history | DashboardController@myOrders |
| GET | /user/dashboard/saved | Saved events | DashboardController@savedEvents |
| GET | /user/dashboard/notifications | Notifications | DashboardController@notifications |
| POST | /dashboard/notifications/{notification}/read | Mark read | DashboardController@markAsRead |
| POST | /dashboard/notifications/read-all | Mark all read | DashboardController@markAllAsRead |
| GET | /user/dashboard/following | Following list | DashboardController@following |
| GET | /user/dashboard/followers | Followers list | DashboardController@followers |
| GET | /user/dashboard/calendar | Calendar view | DashboardController@calendar |
| GET | /user/dashboard/support | Support page | DashboardController@support |
| GET | /user/dashboard/ticket/{ticket} | View ticket | DashboardController@viewTicket |
| POST | /events/create | Create event page | EventsController@create_event |
| POST | /events/store | Store event | EventsController@store |
| PUT | /events/{event} | Update event | EventsController@update |
| DELETE | /events/{event} | Delete event | EventsController@destroy |
| POST | /events/{id}/like | Toggle like | LikeController@toggle |
| POST | /events/{id}/save | Toggle save | SavedEventController@toggle |
| POST | /events/{event}/comment | Post comment | EventsController@comment |
| POST | /events/comment/{comment}/like | Like comment | EventsController@likeComment |
| DELETE | /events/comment/{comment} | Delete comment | EventsController@deleteComment |
| POST | /trends/store | Create trend | TrendsController@store |
| POST | /trends/create | Create trend page | TrendsController@create |
| POST | /trends/{trend}/like | Toggle like | TrendsController@toggleLike |
| POST | /trends/{trend}/comment | Post comment | TrendsController@comment |
| DELETE | /trends/{trend} | Delete trend | TrendsController@destroy |
| PUT | /trends/{trend} | Update trend | TrendsController@update |
| POST | /trends/comment/{comment}/like | Like comment | TrendsController@likeComment |
| DELETE | /trends/comment/{comment} | Delete comment | TrendsController@deleteComment |
| POST | /user/{user}/follow | Follow user | UserController@follow |
| DELETE | /user/{user}/unfollow | Unfollow user | UserController@unfollow |
| POST | /organizer/store | Create organizer | OrganizersController@store |
| POST | /organizer/{organizer}/follow | Toggle follow | OrganizerFollowController@toggleFollow |
| POST | /events/{event}/waitlist/join | Join waitlist | WaitlistController@join |
| POST | /events/{event}/waitlist/leave | Leave waitlist | WaitlistController@leave |
| POST | /reviews | Submit review | ReviewController@store |
| DELETE | /reviews/{review} | Delete review | ReviewController@destroy |
| POST | /site-reviews | Site review | HomeController@store |

### Payment Endpoints (Auth + Email Verified)

| Method | Route | Purpose | Controller |
|--------|-------|---------|------------|
| GET | /payment/{event} | Payment page | PaymentController@paymentPage |
| GET | /payment/fx-quote | FX rate quote | PaymentController@fxQuote |
| POST | /payment/process | Process payment | PaymentController@processPayment |
| POST | /flutterwave/pay | Init payment | FlutterwaveController@initialize |
| GET | /flutterwave/callback | Payment callback | FlutterwaveController@callback |
| POST | /ticket/{ticket}/transfer | Transfer ticket | TicketController@transfer |
| POST | /ticket/transfer/{transfer}/cancel | Cancel transfer | TicketController@cancelTransfer |
| POST | /ticket/transfer/confirm/{token} | Confirm transfer | TicketController@confirmTransfer |

### Organizer Endpoints (Auth + Email Verified)

| Method | Route | Purpose | Controller |
|--------|-------|---------|------------|
| GET | /dashboard/organizer/settings | Organizer settings | DashboardController@organizerSettings |
| POST | /dashboard/organizer/settings | Update settings | DashboardController@updateOrganizerSettings |
| GET | /dashboard/organizer/profile | Organizer profile | DashboardController@organizerProfile |
| GET | /dashboard/organizer/team | Team page | (via OrganizerTeamController) |
| POST | /dashboard/organizer/team | Add member | OrganizerTeamController@add |
| PUT | /dashboard/organizer/team/{member} | Update role | OrganizerTeamController@updateRole |
| DELETE | /dashboard/organizer/team/{member} | Remove member | OrganizerTeamController@remove |
| GET | /organizer/analytics | Analytics | OrganizerAnalyticsController@index |
| POST | /organizer/promo/store | Create promo | OrganizerAnalyticsController@storePromo |
| POST | /organizer/promo/{promoCode}/toggle | Toggle promo | OrganizerAnalyticsController@togglePromo |
| GET | /organizer/payouts | Payout history | PayoutController@index |
| POST | /organizer/payouts/request | Request payout | PayoutController@store |
| GET | /dashboard/events/{event}/retargeting | Retargeting | DashboardController@retargeting |
| POST | /dashboard/events/{event}/send-offer | Send offer | DashboardController@sendOffer |
| POST | /dashboard/events/{event}/boost | Toggle boost | DashboardController@toggleBoost |
| GET | /dashboard/events/{event}/boost/select | Boost plans | BoostController@selectPlan |
| POST | /dashboard/events/{event}/boost/init | Init boost | BoostController@initialize |
| GET | /boost/callback | Boost callback | BoostController@callback |
| POST | /organizer/tier/buy | Buy tier | TierController@buyTier |
| GET | /organizer/tier/callback | Tier callback | TierController@callback |

### Real-Time Messaging Endpoints (Auth + Email Verified)

| Method | Route | Purpose | Controller |
|--------|-------|---------|------------|
| GET | /user/dashboard/messages | Messages page | ChatController@index |
| GET | /user/dashboard/messages/recipients | Recipients list | ChatController@recipients |
| POST | /user/dashboard/messages/conversations | Create conversation | ChatController@createConversation |
| GET | /user/dashboard/messages/conversations/{conversation}/messages | Get messages | ChatController@messages |
| GET | /user/dashboard/messages/conversations/{conversation}/info | Conversation info | ChatController@conversationInfo |
| POST | /user/dashboard/messages/conversations/{conversation}/read | Mark read | ChatController@markRead |
| POST | /user/dashboard/messages/messages/{message}/delivered | Mark delivered | ChatController@markDelivered |
| PATCH | /user/dashboard/messages/conversations/{conversation}/preferences | Update prefs | ChatController@updateConversationPreferences |
| POST | /user/dashboard/messages/conversations/{conversation}/clear | Clear chat | ChatController@clearConversation |
| DELETE | /user/dashboard/messages/conversations/{conversation} | Delete conversation | ChatController@deleteConversation |
| GET | /user/dashboard/messages/attachments/{attachment} | Download attachment | ChatController@downloadAttachment |
| GET | /user/dashboard/messages/attachments/{attachment}/view | View attachment | ChatController@viewAttachment |
| POST | /user/dashboard/messages/messages/{message}/reactions | Toggle reaction | ChatController@toggleReaction |
| POST | /user/dashboard/messages/messages/{message}/report | Report message | ChatController@reportMessage |
| GET | /user/dashboard/messages/events | Search events | ChatController@eventSearch |
| POST | /user/dashboard/messages/events/{event}/broadcast | Broadcast to event | ChatController@broadcastToEvent |
| POST | /messages/{conversation} | Send message | ChatController@sendMessage |
| POST | /messages/group/{event} | Join group | ChatController@joinGroup |
| POST | /messages/users/{user}/block | Block user | ChatController@blockUser |
| DELETE | /messages/users/{user}/block | Unblock user | ChatController@unblockUser |
| POST | /messages/users/{user}/report | Report user | ChatController@reportUser |
| POST | /user/presence/ping | Ping presence | PresenceController@ping |
| GET | /user/presence/{user} | Get presence | PresenceController@status |

### Admin Endpoints (Auth + Admin Role)

| Method | Route | Purpose | Controller |
|--------|-------|---------|------------|
| GET | /admin | Dashboard | AdminController@index |
| GET | /admin/users | Users list | AdminController@users |
| DELETE | /admin/users/{user} | Delete user | AdminController@deleteUser |
| GET | /admin/organizers | Organizers list | AdminController@organizers |
| POST | /admin/organizers/{organizer}/verify | Verify organizer | AdminController@verifyOrganizer |
| DELETE | /admin/organizers/{organizer} | Delete organizer | AdminController@deleteOrganizer |
| GET | /admin/organizers/{organizer}/edit | Edit organizer | AdminController@editOrganizer |
| PUT | /admin/organizers/{organizer} | Update organizer | AdminController@updateOrganizer |
| GET | /admin/organizers/{organizer}/analytics | Organizer analytics | AdminController@organizerAnalytics |
| GET | /admin/events | Events list | AdminController@events |
| DELETE | /admin/events/{event} | Delete event | AdminController@deleteEvent |
| GET | /admin/finance | Finance overview | AdminController@finance |
| GET | /admin/faqs | FAQs list | AdminController@faqs |
| POST | /admin/faqs | Create FAQ | AdminController@storeFaq |
| PUT | /admin/faqs/{faq} | Update FAQ | AdminController@updateFaq |
| DELETE | /admin/faqs/{faq} | Delete FAQ | AdminController@deleteFaq |
| GET | /admin/reviews | Reviews list | AdminController@reviews |
| DELETE | /admin/reviews/{review} | Delete review | AdminController@deleteReview |
| GET | /admin/trends | Trends list | AdminController@trends |
| POST | /admin/trends/{trend}/toggle-editors-pick | Toggle pick | AdminController@toggleEditorsPick |
| GET | /admin/payouts | Payouts list | AdminController@payouts |
| POST | /admin/payouts/{payout}/status | Update payout | AdminController@updatePayoutStatus |
| GET | /admin/promos | Promo codes list | AdminController@promos |
| DELETE | /admin/promos/{promo} | Delete promo | AdminController@deletePromo |
| GET | /admin/payment-flags | Payment flags | AdminController@paymentFlags |
| POST | /admin/payment-flags/{flag} | Update flag | AdminController@updatePaymentFlag |

---

# 11. AUTHENTICATION

## Current Authentication Flow

### Registration
1. User navigates to `/signup`
2. User fills in: first_name, last_name, email, password, password_confirmation
3. Validation: required fields, email format, password min 8 chars, password confirmation
4. User created with hashed password
5. Email verification notification sent
6. User redirected to login with success message

### Login
1. User navigates to `/login`
2. User fills in: email, password
3. Validation: required fields, valid credentials
4. Authentication attempted via Laravel's Auth facade
5. On success: redirect to intended URL (usually dashboard)
6. On failure: return with error "Invalid credentials"

### Google OAuth
1. User clicks "Sign in with Google"
2. Redirected to Google OAuth consent screen
3. Google redirects back to `/auth/google/callback`
4. System checks if google_id exists in database
5. If exists: log user in
6. If not: create new user with Google data, log in
7. Redirect to dashboard

### Email Verification
1. On registration, email verification notification sent
2. User clicks verification link in email (contains ID and hash)
3. System verifies the hash matches
4. User's `email_verified_at` is set
5. User is redirected to dashboard with verified status

### Password Reset
1. User clicks "Forgot Password" on login page
2. User enters email address
3. System sends password reset link via email
4. User clicks link → token validation
5. User enters new password + confirmation
6. Password is updated
7. User redirected to login

### Session Management
- Sessions stored in database
- Session lifetime: 120 minutes (configurable)
- Session driver: database
- Remember token for persistent login
- Logout destroys session

### Authorization
- **Admin middleware:** checks `is_admin` flag on User model
- **Verified middleware:** checks `email_verified_at` is not null
- **Auth middleware:** checks user is authenticated
- **Policies:** EventPolicy (authorize event CRUD), TrendPolicy (authorize trend CRUD)

### Security Features
- Passwords hashed with bcrypt (12 rounds)
- CSRF protection on all forms
- XSS protection via Blade's {{ }} escaping
- Rate limiting on login attempts (throttle middleware)
- Rate limiting on email verification (6/1min)
- Rate limiting on location autocomplete (60/1min)
- Signed routes for email verification links
- SQL injection prevention via Eloquent ORM

---

# 12. FILE STORAGE

## Current Storage Configuration

**Disk:** Local (public)  
**Root:** `storage/app/public`  
**Symlink:** `public/storage → storage/app/public`  

### Uploaded File Types

| Type | Location | Allowed Formats | Max Size | Description |
|------|----------|----------------|----------|-------------|
| Event Images | storage/events/ | jpg, jpeg, png | 50MB | Event media |
| Event Videos | storage/events/ | mp4, mov, avi, wmv, webm | 50MB | Event videos |
| Trend Images | storage/trends/ | jpg, jpeg, png | 50MB | Trend media |
| Trend Videos | storage/trends/ | mp4, mov, avi, wmv, webm | 50MB | Trend videos |
| Profile Pictures | storage/ (profile_pics) | jpg, jpeg, png | - | User avatars |
| Organizer Images | storage/ (organizer_image) | jpg, jpeg, png | - | Organizer logos |
| QR Codes | public/storage/qrcodes/ | png | - | Generated QR codes |
| Message Attachments | storage/ (attachments) | Any | - | Chat file attachments |
| Experience Media | storage/ (experiences) | image, video | - | Stories media |

### AWS S3 (Configured but not used)
- AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY, AWS_DEFAULT_REGION, AWS_BUCKET configured in .env
- Available for production use but currently local disk is used

---

# 13. NOTIFICATIONS

## Current Notification System

### In-App Notifications
- Database-driven via `notifications` table
- Created by NotificationService (send, sendToMany)
- Types: info, success, warning
- Read tracking: `read_at` timestamp
- Mark single read, mark all read
- Action URL for deep linking

### Notification Events

| Event | Trigger | Recipient | Type | Action URL |
|-------|---------|-----------|------|------------|
| Ticket Purchase Confirmed | Payment successful | Buyer | success | Ticket view |
| Ticket Sale | Payment successful | Organizer | success | Event page |
| Ticket Transfer | Transfer initiated | Recipient (email) | - | Transfer link |
| Special Offer | Organizer sends | Event savers/waitlist | info | Event page |

### Email Notifications
- **TicketPurchased:** Sent to buyer after successful payment with ticket details
- **TicketTransferMail:** Sent to recipient with transfer link and token
- **SpecialOfferMail:** Sent to event savers/waitlist members

### WhatsApp Notifications (Twilio)
- **Ticket Delivery:** Sent to buyer's phone after successful payment
- Uses Twilio API for WhatsApp Business messaging
- Contains event details and ticket download link

### Real-Time Notifications
- **Laravel Reverb** (WebSocket) for real-time messaging events
- Events: MessageSent, MessageSeen, MessageDelivered
- Broadcasts to private channels (`conversation.{id}`, `App.Models.User.{id}`)

---

# 14. BACKGROUND JOBS

## Current Job Configuration

**Queue Connection:** Database  
**Driver:** Database table `jobs`  

### SendTicketNotifications Job
- **Purpose:** Send ticket email and WhatsApp notification after purchase
- **Dispatch:** Called synchronously via `dispatchSync()` after payment verification
- **Handler:** Uses TicketNotificationService to send email and WhatsApp
- **Failure Handling:** Logs errors, does not retry

### Additional Queue Configuration
- php artisan queue:listen --tries=1 (tries once)
- Failed jobs table available but not heavily used

---

# 15. BUSINESS RULES

## Complete Business Rules Catalog

### Event Rules
1. Only upcoming events are shown in main listings (event_date > now, or event_date = today and end_time >= now)
2. Events are sorted by: boosted first, then likes count, then created date
3. An event is "sold out" when total paid tickets >= total ticket quantity (regular + vip + vvip)
4. Event can have up to 5 media files
5. Media files max 50MB each
6. Event end time must be after start time
7. Only verified organizer profiles can create events
8. Event boost costs money and lasts for a specified duration
9. Boosted events get +1000 points in trending score

### Ticket Rules
1. Ticket types: Regular, VIP, VVIP (each with separate price and quantity)
2. Multi-ticket purchase: user can mix ticket types in one transaction
3. Each ticket gets a unique 12-character alphanumeric ticket code
4. Each ticket gets a QR code generated at purchase time
5. Service fee is calculated based on organizer's tier:
   - Free: higher percentage fee
   - Pro: lower percentage fee + fixed fee
   - Elite: lowest percentage fee + fixed fee
6. Default service fee: 5% of base total
7. Promo codes can be percentage-based or fixed amount
8. Promo codes have usage limits and expiration dates
9. Promo codes can be event-specific or organizer-wide
10. Promo code discount is applied before service fee calculation
11. FX conversion is available for multi-currency payments
12. FX rates are cached for 60 minutes
13. Payment verification checks: tx_ref match, amount match, currency match
14. If payment verification fails, purchase is marked as 'failed' and logged

### Transfer Rules
1. Only the ticket owner can initiate a transfer
2. Transfer requires recipient email
3. A unique token is generated for each transfer
4. Transfer can be cancelled while pending
5. Ticket cannot be transferred if already in pending transfer
6. Transfer expires after 48 hours (conceptual, not enforced in current code)

### Waitlist Rules
1. Users can join waitlist for sold-out events
2. Users can leave waitlist at any time
3. Organizer can send special offers to waitlist members

### Organizer Rules
1. Each user can have one organizer profile
2. Organizer can have team members with roles: owner, admin, editor, viewer
3. Only owner can manage team members
4. Organizer tiers: Free (default), Pro, Elite (paid upgrades)
5. Tier determines service fee percentage and features
6. Organizer payouts are requested manually
7. Payout requests go through admin approval
8. Available balance = total earnings - total paid out
9. Earnings = sum of base_total for paid purchases

### Trends Rules
1. Trends feed sorted by: likes count (primary), trending score (secondary)
2. Trending score = (likes * 10 + recent purchases * 50 + boost) - time decay
3. Sponsored trends get priority in feed
4. Editor's picks are manually selected by admin
5. Boost levels increase trend visibility
6. Trend boost expires after set duration
7. Trends can be linked to events for cross-promotion

### User Rules
1. Users must verify email before accessing dashboard
2. Username must be unique
3. DM privacy mode controls who can message
4. Users can block other users
5. Blocked users cannot message or interact
6. Last seen timestamp tracks user activity

### Admin Rules
1. Admin flag is set on user record (is_admin = true)
2. Admin can manage all platform entities
3. Admin can verify organizers
4. Admin can process payout requests
5. Admin can toggle editor's pick on trends

### Messaging Rules
1. Users can only message if not blocked
2. DM privacy mode must allow messaging
3. Event group chats are open to ticket purchasers
4. Messages can be reported for moderation
5. Blocked users cannot send messages
6. Conversations can be archived, muted, cleared, or deleted

---

# 16. SECURITY ANALYSIS

## Current Security Posture

### Implemented

| Security Feature | Status | Details |
|-----------------|--------|---------|
| Password Hashing | ✅ | bcrypt, 12 rounds |
| CSRF Protection | ✅ | Laravel's built-in CSRF |
| XSS Protection | ✅ | Blade templating escapes output |
| SQL Injection Prevention | ✅ | Eloquent ORM uses parameterized queries |
| Authentication | ✅ | Laravel Auth with session-based auth |
| Email Verification | ✅ | Built-in email verification |
| Authorization (Policies) | ✅ | EventPolicy, TrendPolicy |
| Middleware | ✅ | auth, verified, admin, throttle |
| Signed Routes | ✅ | Email verification links |
| Rate Limiting | ✅ | Login, email verification, API |
| HTTPS Enforcement | ⚠️ | Configurable, not enforced in code |
| Input Validation | ✅ | Request validation in controllers |
| File Upload Validation | ✅ | Type, size restrictions |

### Gaps

| Gap | Risk | Recommendation |
|-----|------|---------------|
| No API tokens | Unsecured API access | Implement Sanctum or Passport for API |
| No 2FA | Account takeover | Add 2FA option |
| No rate limiting on password reset | Brute force | Add throttle to password reset |
| No content moderation | Abuse | Add content reporting and moderation |
| No audit logging | Compliance | Add activity logging |
| No session timeout on inactivity | Hijacking | Implement idle timeout |
| Admin routes not using named policies | Direct access | Add middleware to admin routes |

---

# 17. PERFORMANCE ANALYSIS

## Current Performance Characteristics

### Strengths
- Pagination on all list endpoints (10 per page)
- Eager loading of relationships to prevent N+1 queries
- Database-driven cache for FX rates
- AJAX loading for infinite scroll on events
- Lazy loading for images

### Weaknesses (to address in mobile)
- No Redis/Memcached (database cache only)
- No CDN for static assets
- No image optimization pipeline
- No database indexing strategy on all foreign keys
- No query caching on heavy queries (trends feed)
- No pagination on comments (potential memory issues)
- QR code generation happens synchronously during payment callback
- No background job for notification delivery (currently synchronous)

---

# 18. MOBILE MIGRATION CHALLENGES

## Challenge Analysis

### Feature: Can it work offline?

| Feature | Offline? | Strategy |
|---------|----------|----------|
| Event browsing | ✅ Partial | Cache last viewed events, show skeleton |
| Event details | ✅ Partial | Cache event details, show cached version |
| Ticket viewing | ✅ Yes | Store tickets locally, QR codes in cache |
| Ticket purchasing | ❌ No | Requires network for payment |
| Trends browsing | ✅ Partial | Cache feed, show cached version |
| Creating trends | ⚠️ Queued | Queue creation, sync when online |
| Liking | ⚠️ Queued | Optimistic UI, queue if offline |
| Commenting | ⚠️ Queued | Queue comments, sync when online |
| Messaging | ⚠️ Queued | Queue messages, send when online |
| Notifications | ✅ Partial | FCM push notifications work offline |
| Profile updates | ⚠️ Queued | Queue updates, sync when online |
| Experiences | ⚠️ Queued | Queue creation, sync when online |

### Needs Caching?
- Events list, event details, trends feed, organizer profiles, user profiles
- Cached with Firestore persistence or React Query cache
- Cache invalidation on pull-to-refresh

### Needs Background Sync?
- Creating trends, posting comments, sending messages, liking content
- Use NetInfo + queue system (React Native Background Fetch)

### Needs Firebase Cloud Messaging?
- All notifications (in-app push notifications)
- Real-time message delivery alerts
- Purchase confirmations
- Transfer notifications

### Needs Local Storage?
- User preferences/settings
- Cached events data
- Offline message queue
- Auth tokens (SecureStore)
- QR code images for offline ticket display

### Needs File Upload?
- Event media (images/videos)
- Trend media (images/videos)
- Profile pictures
- Experience media (images/videos)
- Message attachments

### Needs Image Optimization?
- All uploaded images should be compressed/resized before upload
- Use expo-image-manipulator for client-side optimization
- Cloud Functions for server-side image processing

### Needs Pagination?
- Events list, trends feed, comments, messages, notifications, orders, tickets

### Needs Infinite Scrolling?
- Events list, trends feed, messages

### Needs Maps?
- Event location display (show venue on map)
- Location sharing in messages

### Needs GPS?
- User location for event discovery (nearby events)
- Location tagging in trends

### Needs Camera?
- Profile picture capture
- Event media capture
- Trend media capture
- Experience media capture
- QR code scanning (future: ticket check-in)

### Needs Biometric Login?
- Fingerprint / Face ID for quick login
- Store auth token securely, use biometrics to unlock

### Needs QR Code?
- Ticket display (show QR code for scanning)
- No QR scanning needed (event check-in is web-based)

### Needs Push Notifications?
- Message received
- Ticket purchase confirmed
- Ticket sale (organizer)
- Transfer received
- Special offers
- Event reminders

---

# 19. FIREBASE MIGRATION PLAN

## Firebase Service Mapping

### Firestore (Primary Database)

**Replace:** All MySQL tables  
**Strategy:** Convert all SQL tables to Firestore collections

| SQL Table | Firestore Collection | Notes |
|-----------|---------------------|-------|
| users | users | Firebase Auth integration |
| organizers | organizers | Subcollection or main collection |
| events | events | Main collection, heavy reads |
| event_media | events/{eventId}/media | Subcollection |
| event_comments | events/{eventId}/comments | Subcollection |
| event_comment_likes | events/{eventId}/comments/{commentId}/likes | Subcollection |
| event_views | events/{eventId}/views | Subcollection |
| tickets | tickets | Main collection |
| ticket_purchases | ticket_purchases | Main collection |
| ticket_transfers | ticket_transfers | Main collection |
| trends | trends | Main collection |
| trend_likes | trends/{trendId}/likes | Subcollection |
| trend_comments | trends/{trendId}/comments | Subcollection |
| trend_media | trends/{trendId}/media | Subcollection |
| likes | likes | For event likes |
| saved_events | saved_events | Main collection |
| conversations | conversations | Main collection |
| messages | conversations/{conversationId}/messages | Subcollection |
| message_attachments | messages/{messageId}/attachments | Subcollection |
| message_reads | messages/{messageId}/reads | Subcollection |
| message_deliveries | messages/{messageId}/deliveries | Subcollection |
| message_reactions | messages/{messageId}/reactions | Subcollection |
| notifications | users/{userId}/notifications | Subcollection |
| promo_codes | promo_codes | Main collection |
| payout_requests | payout_requests | Main collection |
| payment_flags | payment_flags | Main collection |
| experiences | experiences | Main collection |
| experience_views | experiences/{experienceId}/views | Subcollection |
| user_follows | user_follows | Main collection |
| organizer_followers | organizer_followers | Main collection |
| organizer_members | organizer_members | Main collection |
| waitlists | waitlists | Main collection |
| reviews | reviews | Main collection |
| contacts | contacts | Main collection |
| faqs | faqs | Main collection |
| newsletter_subscriptions | newsletter_subscriptions | Main collection |
| user_blocks | user_blocks | Main collection |

### Realtime Database

**Use for:** Presence detection (online/offline status)  
**Why:** Realtime Database is optimized for presence and low-latency sync  
**Implementation:** Track user online/offline status using `onDisconnect()`

### Firebase Auth

**Replace:** Laravel authentication (email/password, Google OAuth)  
**Features used:**
- Email/password authentication
- Google OAuth (Google Sign-In)
- Email verification
- Password reset
- Phone authentication (optional, for WhatsApp notifications)

### Cloud Functions

**Replace:** All Laravel services, controllers, jobs, and mail

| Function | Trigger | Purpose |
|----------|---------|---------|
| processPayment | HTTP | Flutterwave payment initialization |
| handlePaymentCallback | HTTP | Payment verification and ticket generation |
| sendTicketEmail | Firestore (ticket_purchase create) | Send email with ticket |
| sendTicketWhatsApp | Firestore (ticket_purchase create) | Send WhatsApp notification |
| updateTrendingScores | Scheduled (every 15 min) | Recalculate trend rankings |
| cleanupExpiredExperiences | Scheduled (every hour) | Delete expired stories |
| sendNotification | Firestore (notification create) | Send FCM push |
| processPayout | HTTP | Initiate payout via Flutterwave |
| generateTicketPDF | HTTP | Generate PDF ticket |
| sendSpecialOffer | Firestore (offer create) | Email campaign |
| processBoostPayment | HTTP | Event/Trend boost payment |
| validatePromoCode | Callable | Validate promo code |
| getFxQuote | Callable | Get FX rate quote |
| processTransfer | HTTP | Ticket transfer flow |
| sendTransferEmail | Firestore (transfer create) | Email transfer notification |

### Cloud Storage

**Replace:** Local storage (storage/app/public)  
**Use for:** Event media, trend media, profile pictures, organizer images, QR codes, message attachments, experience media  
**Structure:**
```
/users/{userId}/profile.jpg
/organizers/{organizerId}/logo.jpg
/events/{eventId}/media/{fileId}.jpg
/trends/{trendId}/media/{fileId}.jpg
/qrcodes/{ticketCode}.png
/messages/{messageId}/attachments/{fileId}.jpg
/experiences/{experienceId}.jpg
```

### Cloud Messaging (FCM)

**Replace:** In-app notifications (database)  
**Use for:** Push notifications for:
- New messages
- Ticket purchase confirmation
- Sale notification to organizer
- Transfer received
- Special offers
- Event reminders

### Remote Config

**Use for:** Feature flags, app configuration, default settings
- Service fee percentages
- Feature toggles
- App theme configuration
- API endpoints

### App Check

**Use for:** Prevent abuse, verify requests come from your app
- Device attestation
- App integrity verification

### Firebase Analytics

**Use for:** Track user behavior, event analytics, conversion tracking
- Screen views
- Purchases
- User engagement
- Crash-free sessions

### Crashlytics

**Use for:** Crash reporting, error tracking, stability monitoring
- Real-time crash reporting
- Error grouping
- User impact analysis

### Performance Monitoring

**Use for:** Monitor app performance, network requests, screen rendering
- App startup time
- Screen rendering time
- Network request latency
- Slow function detection

### Firebase Emulators

**Use for:** Local development and testing
- Firestore emulator
- Auth emulator
- Functions emulator
- Storage emulator
- Emulator UI for debugging

---

# 20. REACT NATIVE ARCHITECTURE

## Recommended Architecture

```
┌──────────────────────────────────────────────────────────────┐
│                    React Native App (Expo)                    │
│                                                              │
│  ┌──────────────┐  ┌──────────────┐  ┌──────────────┐       │
│  │  Expo Router  │  │    Screens   │  │  Components  │       │
│  │  (Navigation) │  │  (30+)       │  │  (Reusable)  │       │
│  └──────────────┘  └──────────────┘  └──────────────┘       │
│                                                              │
│  ┌──────────────┐  ┌──────────────┐  ┌──────────────┐       │
│  │  Zustand     │  │  React Query │  │  Firebase    │       │
│  │  (State)     │  │  (Server)    │  │  SDK         │       │
│  └──────────────┘  └──────────────┘  └──────────────┘       │
│                                                              │
│  ┌──────────────┐  ┌──────────────┐  ┌──────────────┐       │
│  │  React Hook  │  │  Zod         │  │  i18n        │       │
│  │  Form        │  │  (Validation)│  │  (L10n)      │       │
│  └──────────────┘  └──────────────┘  └──────────────┘       │
│                                                              │
│  ┌──────────────┐  ┌──────────────┐                          │
│  │  NetInfo     │  │  AsyncStorage│                          │
│  │  (Offline)   │  │  (Cache)     │                          │
│  └──────────────┘  └──────────────┘                          │
└──────────────────────────────────────────────────────────────┘
                           │
                           ▼
┌──────────────────────────────────────────────────────────────┐
│                    Firebase Backend                           │
│                                                              │
│  Firestore  │  Auth  │  Functions  │  Storage  │  FCM        │
│  (NoSQL DB) │  (Auth)│  (Business) │  (Files)  │  (Push)     │
│             │        │  (Logic)    │           │             │
└──────────────────────────────────────────────────────────────┘
```

## Architecture Decisions

### Expo vs Bare React Native
**Recommendation:** Expo (Managed Workflow)  
**Reasons:**
- Faster development
- OTA updates via EAS Update
- Built-in support for camera, maps, notifications, biometrics
- Easy deployment via EAS Build
- No native module configuration needed for most features

### State Management
**Recommendation:** Zustand + React Query (TanStack Query)  
**Zustand for:** Client state (auth, UI state, theme, preferences)  
**React Query for:** Server state (events, trends, tickets, data fetching)  
**Reasons:**
- Zustand is lightweight, TypeScript-friendly, and simple
- React Query provides caching, background sync, pagination, optimistic updates
- Separates concerns between client and server state

### Navigation
**Recommendation:** Expo Router (file-based routing)  
**Structure:**
```
app/
  (auth)/          # Auth screens
  (tabs)/          # Main tab navigation
  (dashboard)/     # Dashboard screens
  event/           # Event-related screens
  trend/           # Trend-related screens
  message/         # Messaging screens
  admin/           # Admin screens
```

### Caching Strategy
- **Firestore Persistence:** Enable offline persistence for Firestore
- **React Query Cache:** Cache API responses, stale time configurable per query
- **AsyncStorage:** User preferences, auth tokens, lightweight cache
- **SecureStore:** Sensitive data (auth tokens, API keys)

### Offline Strategy
- **Firestore Offline Persistence:** Automatic read/write cache
- **Pending Queue:** Queue writes (likes, comments, messages) when offline
- **NetInfo:** Monitor connectivity state
- **Optimistic UI:** Update UI immediately, sync when online
- **Conflict Resolution:** Last-write-wins for most operations

---

# 21. RECOMMENDED LIBRARIES

## Core Libraries

| Library | Purpose | Version |
|---------|---------|---------|
| expo | Framework | ~52 |
| expo-router | File-based navigation | ~4 |
| @react-navigation/native | Navigation core | ^7 |
| expo-status-bar | Status bar | ^2 |
| react-native-screens | Native screen containers | ^4 |
| react-native-safe-area-context | Safe area handling | ^5 |

## Firebase Libraries

| Library | Purpose |
|---------|---------|
| @react-native-firebase/app | Core Firebase |
| @react-native-firebase/auth | Authentication |
| @react-native-firebase/firestore | Firestore database |
| @react-native-firebase/functions | Cloud Functions |
| @react-native-firebase/storage | Cloud Storage |
| @react-native-firebase/messaging | Cloud Messaging (FCM) |
| @react-native-firebase/crashlytics | Crash reporting |
| @react-native-firebase/analytics | Analytics |
| @react-native-firebase/performance | Performance monitoring |
| @react-native-firebase/remote-config | Remote configuration |
| @react-native-firebase/app-check | App security |

## State Management & Data

| Library | Purpose |
|---------|---------|
| zustand | Client state management |
| @tanstack/react-query | Server state, caching, pagination |
| @tanstack/react-query-devtools | Dev tools for React Query |

## Forms & Validation

| Library | Purpose |
|---------|---------|
| react-hook-form | Form management |
| @hookform/resolvers | Validation resolver |
| zod | Schema validation |

## UI Components

| Library | Purpose |
|---------|---------|
| react-native-paper | Material Design components |
| react-native-vector-icons | Icons |
| @expo/vector-icons | Icons (included with Expo) |
| react-native-reanimated | Animations |
| react-native-gesture-handler | Gesture handling |
| lottie-react-native | Lottie animations |
| react-native-skeleton-placeholder | Loading skeletons |
| react-native-toast-message | Toast notifications |
| react-native-modal | Modal dialogs |

## Navigation & Maps

| Library | Purpose |
|---------|---------|
| react-native-maps | Maps (Google Maps) |
| expo-location | GPS location |
| react-native-geocoding | Reverse geocoding |

## Media & Camera

| Library | Purpose |
|---------|---------|
| expo-image-picker | Image/video picker |
| expo-camera | Camera |
| expo-image-manipulator | Image resizing/compression |
| expo-video-player | Video playback |
| react-native-video | Video player |
| expo-file-system | File system access |

## Auth & Security

| Library | Purpose |
|---------|---------|
| expo-secure-store | Secure token storage |
| expo-local-authentication | Biometric auth |
| expo-crypto | Cryptographic operations |

## QR Codes

| Library | Purpose |
|---------|---------|
| react-native-qrcode-svg | QR code generation |
| expo-barcode-scanner | QR code scanning (future) |

## Notifications

| Library | Purpose |
|---------|---------|
| expo-notifications | Push notifications |
| expo-device | Device info for notifications |

## Offline & Network

| Library | Purpose |
|---------|---------|
| @react-native-community/netinfo | Network connectivity |
| @react-native-async-storage/async-storage | Async storage |
| react-native-mmkv | High-performance storage |

## PDF Generation

| Library | Purpose |
|---------|---------|
| react-native-html-to-pdf | Generate PDF from HTML |
| expo-print | Print/PDF generation |
| react-native-share | Share files |

## Payments

| Library | Purpose |
|---------|---------|
| flutterwave-react-native | Flutterwave direct integration |
| react-native-webview | WebView for payment pages |

## Performance

| Library | Purpose |
|---------|---------|
| react-native-fast-image | Optimized image loading |
| react-native-optimized-flatlist | High-performance lists |
| react-native-blob-util | File downloads |

## Internationalization

| Library | Purpose |
|---------|---------|
| expo-localization | Locale detection |
| i18next | Internationalization |
| react-i18next | React integration |

---

# 22. RECOMMENDED FOLDER STRUCTURE

## React Native + Firebase Project Structure

```
akavaako-mobile/
├── app/                              # Expo Router (File-based routing)
│   ├── _layout.tsx                   # Root layout (providers, auth check)
│   ├── index.tsx                     # Entry point (redirect based on auth)
│   │
│   ├── (auth)/                       # Auth screens (no tabs)
│   │   ├── _layout.tsx               # Auth layout (stack navigator)
│   │   ├── login.tsx                 # Login screen
│   │   ├── signup.tsx                # Registration screen
│   │   ├── forgot-password.tsx       # Forgot password
│   │   ├── reset-password.tsx        # Password reset
│   │   └── verify-email.tsx          # Email verification
│   │
│   ├── (tabs)/                       # Main tab navigation
│   │   ├── _layout.tsx               # Tab layout
│   │   ├── index.tsx                 # Home tab
│   │   ├── explore.tsx               # Discover/Explore tab
│   │   ├── trends.tsx                # Trends feed tab
│   │   ├── messages.tsx              # Messages tab (conversation list)
│   │   └── profile.tsx               # Profile tab
│   │
│   ├── (dashboard)/                  # User dashboard (stack)
│   │   ├── _layout.tsx               # Dashboard layout
│   │   ├── index.tsx                 # Dashboard overview
│   │   ├── tickets.tsx               # My tickets
│   │   ├── orders.tsx                # Order history
│   │   ├── saved.tsx                 # Saved events
│   │   ├── following.tsx             # Following list
│   │   ├── followers.tsx             # Followers list
│   │   ├── notifications.tsx         # Notifications
│   │   ├── calendar.tsx              # Calendar view
│   │   ├── profile.tsx               # Edit profile
│   │   ├── security.tsx              # Security settings
│   │   └── support.tsx               # Support page
│   │
│   ├── event/                        # Event-related screens
│   │   ├── [id].tsx                  # Event detail
│   │   ├── create.tsx                # Create event
│   │   ├── edit.tsx                  # Edit event
│   │   ├── payment.tsx               # Checkout/payment
│   │   ├── callback.tsx              # Payment callback
│   │   └── boost.tsx                 # Boost event
│   │
│   ├── ticket/                       # Ticket screens
│   │   ├── [id].tsx                  # Ticket view
│   │   ├── transfer.tsx              # Transfer ticket
│   │   └── accept-transfer.tsx       # Accept transfer
│   │
│   ├── trend/                        # Trend screens
│   │   ├── [id].tsx                  # Trend detail
│   │   └── create.tsx                # Create trend
│   │
│   ├── message/                      # Messaging screens
│   │   ├── [conversationId].tsx      # Conversation thread
│   │   ├── new.tsx                    # New conversation
│   │   └── group.tsx                 # Group chat
│   │
│   ├── organizer/                    # Organizer screens
│   │   ├── [id].tsx                  # Organizer profile
│   │   ├── settings.tsx              # Organizer settings
│   │   ├── analytics.tsx             # Analytics dashboard
│   │   ├── events.tsx                # Event management
│   │   ├── payouts.tsx               # Payout history
│   │   ├── promo-codes.tsx           # Promo code management
│   │   └── team.tsx                  # Team management
│   │
│   ├── user/                         # User screens
│   │   ├── [id].tsx                  # User profile
│   │   └── experiences.tsx           # User experiences
│   │
│   ├── admin/                        # Admin screens
│   │   ├── _layout.tsx               # Admin layout
│   │   ├── index.tsx                 # Admin dashboard
│   │   ├── users.tsx                 # User management
│   │   ├── organizers.tsx            # Organizer management
│   │   ├── events.tsx                # Event management
│   │   ├── finance.tsx               # Finance overview
│   │   ├── faqs.tsx                  # FAQ management
│   │   ├── reviews.tsx               # Review management
│   │   ├── trends.tsx                # Trend management
│   │   ├── payouts.tsx               # Payout management
│   │   ├── promos.tsx                # Promo code management
│   │   └── payment-flags.tsx         # Payment flag management
│   │
│   └── static/                       # Static pages
│       ├── terms.tsx
│       ├── privacy.tsx
│       ├── payment-policy.tsx
│       ├── contact.tsx
│       └── faq.tsx
│
├── src/                              # Source code
│   ├── api/                          # API layer
│   │   ├── client.ts                 # Axios/Firebase client
│   │   ├── events.ts                 # Event API functions
│   │   ├── trends.ts                 # Trend API functions
│   │   ├── tickets.ts                # Ticket API functions
│   │   ├── auth.ts                   # Auth API functions
│   │   ├── messages.ts               # Message API functions
│   │   ├── organizers.ts             # Organizer API functions
│   │   ├── admin.ts                  # Admin API functions
│   │   ├── payments.ts               # Payment API functions
│   │   └── notifications.ts          # Notification API functions
│   │
│   ├── components/                   # Reusable components
│   │   ├── ui/                       # UI primitives
│   │   │   ├── Button.tsx
│   │   │   ├── Input.tsx
│   │   │   ├── Card.tsx
│   │   │   ├── Badge.tsx
│   │   │   ├── Avatar.tsx
│   │   │   ├── Skeleton.tsx
│   │   │   ├── EmptyState.tsx
│   │   │   ├── ErrorState.tsx
│   │   │   ├── LoadingSpinner.tsx
│   │   │   ├── Toast.tsx
│   │   │   ├── Modal.tsx
│   │   │   ├── BottomSheet.tsx
│   │   │   └── Divider.tsx
│   │   │
│   │   ├── event/                    # Event components
│   │   │   ├── EventCard.tsx
│   │   │   ├── EventGrid.tsx
│   │   │   ├── EventDetail.tsx
│   │   │   ├── TicketSelector.tsx
│   │   │   ├── MediaGallery.tsx
│   │   │   ├── EventComment.tsx
│   │   │   ├── EventCommentList.tsx
│   │   │   └── SimilarEvents.tsx
│   │   │
│   │   ├── trend/                    # Trend components
│   │   │   ├── TrendCard.tsx
│   │   │   ├── TrendFeed.tsx
│   │   │   ├── TrendDetail.tsx
│   │   │   ├── TrendComment.tsx
│   │   │   └── TrendMediaViewer.tsx
│   │   │
│   │   ├── ticket/                   # Ticket components
│   │   │   ├── TicketCard.tsx
│   │   │   ├── TicketQRCode.tsx
│   │   │   ├── TicketPDF.tsx
│   │   │   └── TransferForm.tsx
│   │   │
│   │   ├── message/                  # Message components
│   │   │   ├── ConversationList.tsx
│   │   │   ├── MessageBubble.tsx
│   │   │   ├── MessageInput.tsx
│   │   │   ├── AttachmentPreview.tsx
│   │   │   ├── LocationPicker.tsx
│   │   │   ├── EventShare.tsx
│   │   │   ├── ReactionPicker.tsx
│   │   │   └── TypingIndicator.tsx
│   │   │
│   │   ├── organizer/               # Organizer components
│   │   │   ├── OrganizerCard.tsx
│   │   │   ├── OrganizerHeader.tsx
│   │   │   ├── AnalyticsChart.tsx
│   │   │   ├── PayoutCard.tsx
│   │   │   └── TeamMemberList.tsx
│   │   │
│   │   ├── user/                     # User components
│   │   │   ├── UserCard.tsx
│   │   │   ├── UserHeader.tsx
│   │   │   ├── ExperienceStory.tsx
│   │   │   └── ExperienceViewer.tsx
│   │   │
│   │   ├── home/                     # Home components
│   │   │   ├── HeroSection.tsx
│   │   │   ├── CategoryList.tsx
│   │   │   ├── TopOrganizers.tsx
│   │   │   └── NewsletterSignup.tsx
│   │   │
│   │   ├── admin/                    # Admin components
│   │   │   ├── AdminMetricCard.tsx
│   │   │   ├── AdminTable.tsx
│   │   │   ├── AdminActionModal.tsx
│   │   │   └── AdminFilter.tsx
│   │   │
│   │   └── shared/                   # Shared components
│   │       ├── Header.tsx
│   │       ├── SearchBar.tsx
│   │       ├── FilterChips.tsx
│   │       ├── Pagination.tsx
│   │       ├── PullToRefresh.tsx
│   │       ├── NetworkStatus.tsx
│   │       ├── OfflineBanner.tsx
│   │       ├── ConfirmDialog.tsx
│   │       └── ImagePicker.tsx
│   │
│   ├── hooks/                        # Custom hooks
│   │   ├── useAuth.ts                # Auth state and actions
│   │   ├── useEvents.ts              # Event queries
│   │   ├── useTrends.ts              # Trend queries
│   │   ├── useTickets.ts             # Ticket queries
│   │   ├── useMessages.ts            # Message queries
│   │   ├── useNotifications.ts       # Notification queries
│   │   ├── useOrganizer.ts           # Organizer queries
│   │   ├── useAdmin.ts               # Admin queries
│   │   ├── usePayments.ts            # Payment mutations
│   │   ├── useNetwork.ts             # Network status
│   │   ├── useOfflineQueue.ts        # Offline queue
│   │   ├── useLocation.ts            # GPS location
│   │   ├── useCamera.ts              # Camera/Image picker
│   │   ├── usePushNotifications.ts   # FCM setup
│   │   ├── useBiometric.ts           # Biometric auth
│   │   └── useDebounce.ts            # Debounce hook
│   │
│   ├── store/                        # Zustand stores
│   │   ├── authStore.ts              # Auth state
│   │   ├── uiStore.ts                # UI state (theme, modals)
│   │   ├── notificationStore.ts       # Notification state
│   │   ├── messageStore.ts           # Message state
│   │   └── preferencesStore.ts       # User preferences
│   │
│   ├── services/                     # Business logic services
│   │   ├── firebase.ts               # Firebase initialization
│   │   ├── auth.ts                   # Auth service
│   │   ├── payments.ts               # Payment service
│   │   ├── notifications.ts          # Push notification service
│   │   ├── storage.ts                # File upload service
│   │   ├── pricing.ts                # Pricing calculation
│   │   ├── fx.ts                     # FX conversion
│   │   ├── pdf.ts                    # PDF generation
│   │   └── queue.ts                  # Offline queue service
│   │
│   ├── utils/                        # Utility functions
│   │   ├── format.ts                 # Date, currency, number formatting
│   │   ├── validation.ts             # Validation schemas (Zod)
│   │   ├── constants.ts              # App constants
│   │   ├── storage.ts                # AsyncStorage helpers
│   │   ├── permissions.ts            # Permission requests
│   │   ├── analytics.ts              # Analytics helpers
│   │   └── errorHandler.ts           # Error handling utilities
│   │
│   ├── theme/                        # Theme configuration
│   │   ├── index.ts                  # Theme provider
│   │   ├── colors.ts                 # Color palette
│   │   ├── typography.ts             # Font styles
│   │   ├── spacing.ts                # Spacing scale
│   │   └── darkMode.ts               # Dark mode theme
│   │
│   └── types/                        # TypeScript types
│       ├── models.ts                 # Data models (Event, User, etc.)
│       ├── api.ts                    # API response types
│       ├── navigation.ts             # Navigation types
│       └── firebase.ts               # Firebase type extensions
│
├── functions/                        # Firebase Cloud Functions
│   ├── src/
│   │   ├── index.ts                  # Function exports
│   │   ├── payments.ts               # Payment functions
│   │   ├── notifications.ts          # Notification functions
│   │   ├── tickets.ts                # Ticket functions
│   │   ├── analytics.ts              # Analytics functions
│   │   ├── cleanup.ts                # Cleanup functions
│   │   └── utils.ts                  # Shared utilities
│   ├── package.json
│   └── tsconfig.json
│
├── app.json                          # Expo configuration
├── eas.json                           # EAS Build configuration
├── firebase.json                      # Firebase configuration
├── .env                                # Environment variables
├── .env.example                        # Environment template
├── package.json
├── tsconfig.json
├── babel.config.js
├── metro.config.js
└── tailwind.config.js                 # NativeWind config (if used)
```

---

# 23. FEATURE-BY-FEATURE MIGRATION PLAN

## Migration Order (Priority-Based)

### Phase 1: Foundation (Week 1-2)
1. **Project Setup**
   - Initialize Expo project with TypeScript
   - Configure Firebase project (Firestore, Auth, Storage, Functions, FCM)
   - Set up ESLint, Prettier
   - Configure EAS Build for Android/iOS

2. **Authentication**
   - Firebase Auth setup (email/password, Google)
   - Login screen
   - Registration screen
   - Email verification
   - Password reset
   - Auth state management (Zustand)

3. **Navigation**
   - Expo Router setup
   - Auth flow (login → tabs)
   - Tab navigation (Home, Explore, Trends, Messages, Profile)
   - Stack navigators for detail screens

### Phase 2: Core Features (Week 3-5)
4. **Homepage**
   - Featured events section
   - Category list
   - Top organizers
   - Newsletter signup

5. **Event Discovery**
   - Events list with pagination
   - Search by name/location
   - Category filtering
   - Date-based filtering
   - Event detail screen
   - Media gallery
   - Comments section

6. **User Dashboard**
   - Dashboard overview
   - Profile management
   - Security settings
   - Notifications
   - Saved events
   - Calendar view

### Phase 3: Ticketing & Payments (Week 6-8)
7. **Ticket Purchasing**
   - Ticket selector (Regular/VIP/VVIP)
   - Pricing calculation (with promo codes)
   - FX conversion display
   - Flutterwave payment integration
   - Payment callback handling
   - QR code generation

8. **Ticket Management**
   - My tickets list
   - Ticket detail with QR code
   - PDF download
   - Ticket transfer flow
   - Order history

### Phase 4: Social Features (Week 9-10)
9. **Trends**
   - Trends feed with infinite scroll
   - Create trend post
   - Like/unlike trends
   - Comment on trends
   - Trend detail view
   - Media viewer

10. **User Engagement**
    - Follow/unfollow users
    - Follow/unfollow organizers
    - User profiles
    - Experiences (stories)

### Phase 5: Organizer Tools (Week 11-12)
11. **Organizer Dashboard**
    - Organizer profile management
    - Event CRUD
    - Event media upload
    - Analytics dashboard
    - Promo code management
    - Payout requests
    - Team management
    - Event boosting

### Phase 6: Real-Time Messaging (Week 13-14)
12. **Messaging**
    - Conversation list
    - Real-time messaging
    - Message attachments
    - Location sharing
    - Event sharing
    - Reactions
    - Delivery/read receipts
    - Block/unblock users
    - Report messages
    - Presence detection

### Phase 7: Admin & Advanced Features (Week 15-16)
13. **Admin Dashboard**
    - Admin metrics
    - User management
    - Organizer management
    - Event management
    - Finance overview
    - FAQ management
    - Review management
    - Trend management
    - Payout management
    - Promo code management
    - Payment flag management

14. **Advanced Features**
    - Waitlist management
    - Experience/stories
    - Discovery page
    - Location-based discovery
    - Push notifications
    - Deep linking
    - Offline support

### Phase 8: Polish (Week 17-18)
15. **Performance**
    - Image optimization
    - List performance (FlashList)
    - Cache strategy
    - Bundle size optimization

16. **UX**
    - Animations (Lottie, Reanimated)
    - Dark mode
    - Accessibility
    - Error states
    - Empty states
    - Loading states

17. **Testing**
    - Unit tests (Jest)
    - Integration tests
    - E2E tests (Detox)
    - Firebase Emulator testing

---

# 24. COMPLETE DEVELOPMENT ROADMAP

## Milestone Timeline

```
Week 1-2:   Foundation & Auth
Week 3-5:   Core Features (Home, Events, Dashboard)
Week 6-8:   Ticketing & Payments
Week 9-10:  Social Features (Trends, Users)
Week 11-12: Organizer Tools
Week 13-14: Real-Time Messaging
Week 15-16: Admin & Advanced Features
Week 17-18: Polish, Testing, Deployment
```

## Detailed Tasks

### Sprint 1: Foundation (Week 1-2)
- [ ] Initialize Expo project with TypeScript
- [ ] Create Firebase project (Firestore, Auth, Storage, Functions, FCM)
- [ ] Configure Firebase Admin SDK for Cloud Functions
- [ ] Set up Expo Router with file-based routing
- [ ] Implement auth screens (login, signup, forgot password, verify email)
- [ ] Implement Firebase Auth integration (email/password, Google)
- [ ] Create Zustand auth store
- [ ] Set up React Query with Firebase
- [ ] Create theme system (colors, typography, spacing)
- [ ] Build reusable UI components (Button, Input, Card, etc.)
- [ ] Configure EAS Build for Android/iOS
- [ ] Set up CI/CD with GitHub Actions + EAS

### Sprint 2: Core Features (Week 3-5)
- [ ] Build homepage (hero, categories, top organizers)
- [ ] Implement events list with Firestore pagination
- [ ] Build event detail screen
- [ ] Implement media gallery with zoom
- [ ] Build search functionality
- [ ] Implement category filtering
- [ ] Build date-based filtering
- [ ] Implement comments on events
- [ ] Build user dashboard overview
- [ ] Implement profile management
- [ ] Implement security settings
- [ ] Build notifications screen
- [ ] Build saved events screen
- [ ] Build calendar view
- [ ] Implement newsletter signup

### Sprint 3: Ticketing & Payments (Week 6-8)
- [ ] Build ticket selector UI
- [ ] Implement pricing calculation service
- [ ] Implement promo code validation
- [ ] Implement FX conversion display
- [ ] Implement Flutterwave payment initialization
- [ ] Build payment callback handling
- [ ] Implement QR code generation
- [ ] Build ticket detail screen
- [ ] Implement PDF download
- [ ] Build ticket transfer flow
- [ ] Build order history screen
- [ ] Implement Cloud Functions for payment processing
- [ ] Implement Cloud Functions for ticket generation
- [ ] Implement Cloud Functions for email notifications
- [ ] Implement Cloud Functions for WhatsApp notifications

### Sprint 4: Social Features (Week 9-10)
- [ ] Build trends feed with infinite scroll
- [ ] Implement trend creation with media
- [ ] Implement like/unlike
- [ ] Implement comments on trends
- [ ] Build trend detail screen
- [ ] Implement media viewer
- [ ] Build user profiles
- [ ] Implement follow/unfollow
- [ ] Build experiences (stories) feature
- [ ] Implement experience viewer
- [ ] Implement Cloud Functions for trend scoring

### Sprint 5: Organizer Tools (Week 11-12)
- [ ] Build organizer profile management
- [ ] Implement event CRUD
- [ ] Implement event media upload
- [ ] Build analytics dashboard with charts
- [ ] Implement promo code management
- [ ] Build payout request flow
- [ ] Implement team management
- [ ] Build event boosting flow
- [ ] Implement tier upgrade flow
- [ ] Implement Cloud Functions for payout processing
- [ ] Implement Cloud Functions for boost processing

### Sprint 6: Real-Time Messaging (Week 13-14)
- [ ] Build conversation list
- [ ] Implement real-time messaging with Firestore
- [ ] Build message input with attachments
- [ ] Implement location sharing
- [ ] Implement event sharing
- [ ] Build emoji reaction picker
- [ ] Implement delivery/read receipts
- [ ] Implement block/unblock
- [ ] Implement message reporting
- [ ] Implement presence detection
- [ ] Build group chat creation
- [ ] Implement Cloud Functions for message notifications

### Sprint 7: Admin & Advanced Features (Week 15-16)
- [ ] Build admin dashboard
- [ ] Implement user management
- [ ] Implement organizer management
- [ ] Implement event management
- [ ] Build finance overview
- [ ] Implement FAQ management
- [ ] Implement review management
- [ ] Implement trend management
- [ ] Build payout management
- [ ] Implement promo code management
- [ ] Implement payment flag management
- [ ] Build waitlist management
- [ ] Build discovery page
- [ ] Implement location-based discovery
- [ ] Implement push notifications (FCM)
- [ ] Implement deep linking
- [ ] Implement offline support

### Sprint 8: Polish (Week 17-18)
- [ ] Implement image optimization pipeline
- [ ] Optimize list performance with FlashList
- [ ] Implement caching strategy
- [ ] Optimize bundle size
- [ ] Add animations (Lottie, Reanimated)
- [ ] Implement dark mode
- [ ] Add accessibility labels
- [ ] Build error states
- [ ] Build empty states
- [ ] Build loading states
- [ ] Write unit tests
- [ ] Write integration tests
- [ ] Write E2E tests
- [ ] Test with Firebase Emulator
- [ ] Beta testing
- [ ] App store submission

---

# 25. RISKS

## Risk Assessment

| Risk | Impact | Probability | Mitigation |
|------|--------|-------------|------------|
| **Firestore query limitations** | High | Medium | Design data model to avoid complex queries, use denormalization, use composite indexes |
| **Firestore real-time costs** | Medium | High | Implement caching, limit listeners, use pagination |
| **Offline sync conflicts** | Medium | Medium | Last-write-wins strategy, conflict resolution UI |
| **Flutterwave mobile integration** | High | Low | Use WebView fallback, test with sandbox |
| **Push notification delivery** | Medium | Medium | Implement notification channels, handle permissions |
| **Image upload performance** | Medium | Medium | Compress on client, use Cloud Functions for processing |
| **Real-time messaging scalability** | High | Medium | Limit Firestore reads, use pagination, archive old messages |
| **Cross-platform consistency** | Medium | Low | Test on both platforms, use platform-specific code where needed |
| **Firebase security rules** | High | Medium | Write comprehensive rules, test with emulator |
| **App store approval** | Medium | Low | Follow guidelines, prepare privacy policy |
| **User migration from web** | High | Medium | Provide export/import, maintain both platforms during transition |
| **Third-party API dependencies** | Medium | Medium | Implement fallbacks, retry logic, monitoring |

---

# 26. IMPROVEMENTS

## Recommended Improvements Over Original

### Functional Improvements
1. **Real-time ticket updates** - Show live ticket availability counts
2. **QR code scanning for check-in** - Add organizer check-in feature
3. **In-app push notifications** - Replace email-only notifications with push
4. **Biometric login** - Fingerprint/Face ID for quick access
5. **Location-based discovery** - "Events near me" feature
6. **Social sharing** - Share events to WhatsApp, social media
7. **Event reminders** - Push notification before event starts
8. **Ticket transfer via QR** - Share QR code, recipient scans to claim
9. **Dark mode** - Full dark mode support
10. **Multi-language** - i18n support for local languages
11. **Offline ticket display** - View tickets without internet
12. **Real-time chat with organizers** - Direct messaging to organizers
13. **Event check-in** - Organizer scans QR codes at venue
14. **Rating and reviews** - Post-event rating system
15. **Referral program** - User referral rewards

### Technical Improvements
1. **Image optimization** - Automatic compression and resizing
2. **CDN for assets** - Use Firebase Storage CDN
3. **Serverless architecture** - Auto-scaling, no server management
4. **Real-time data sync** - Instant updates without polling
5. **Offline-first** - Full offline support with sync
6. **Performance monitoring** - Firebase Performance Monitoring
7. **Crash reporting** - Firebase Crashlytics
8. **Analytics** - Firebase Analytics for user behavior
9. **App versioning** - EAS Update for OTA updates
10. **Feature flags** - Firebase Remote Config
11. **Security** - Firebase App Check for API protection
12. **Testing** - Firebase Emulator for local development

---

# 27. MASTER REACT NATIVE REBUILD PROMPT

The following is a complete prompt that another AI coding agent can use to rebuild the entire Akavaako Event Ticketing Platform as a React Native + Firebase mobile application. This prompt contains all the information needed to build a production-grade application without referring back to the original Laravel project.

---

```
# COMPLETE REACT NATIVE + FIREBASE REBUILD PROMPT

You are a Senior React Native Developer with expertise in Firebase, TypeScript, and mobile architecture. Your task is to rebuild the Akavaako Event Ticketing Platform as a React Native (Expo) mobile application with Firebase backend.

## APPLICATION OVERVIEW

Akavaako is a full-featured event ticketing marketplace connecting event organizers with ticket buyers. It supports:
- Event discovery and ticket purchasing
- Multi-tier tickets (Regular, VIP, VVIP)
- Flutterwave payment integration
- QR code ticket generation
- Social features (Trends feed)
- Real-time messaging
- Organizer tools (analytics, payouts, promo codes)
- Admin dashboard

## TECH STACK

### Frontend (Mobile)
- React Native with Expo SDK 52+
- TypeScript
- Expo Router (file-based routing)
- Zustand (client state management)
- React Query (TanStack Query) for server state and caching
- React Hook Form + Zod for forms and validation
- NativeWind (Tailwind CSS for React Native) or React Native Paper
- React Native Reanimated for animations
- Firebase SDK for all backend communication

### Backend (Firebase)
- Firebase Auth (email/password, Google Sign-In)
- Firestore (NoSQL database)
- Firebase Cloud Functions (Node.js/TypeScript)
- Firebase Cloud Storage (file uploads)
- Firebase Cloud Messaging (push notifications)
- Firebase App Check (security)
- Firebase Analytics + Crashlytics + Performance Monitoring

## PROJECT STRUCTURE

Create the project with this exact structure:

```
akavaako-mobile/
├── app/                              # Expo Router pages
│   ├── _layout.tsx                   # Root layout with providers
│   ├── index.tsx                     # Entry point
│   ├── (auth)/                       # Auth screens
│   │   ├── _layout.tsx
│   │   ├── login.tsx
│   │   ├── signup.tsx
│   │   ├── forgot-password.tsx
│   │   ├── reset-password.tsx
│   │   └── verify-email.tsx
│   ├── (tabs)/                       # Main tab navigation
│   │   ├── _layout.tsx
│   │   ├── index.tsx                 # Home
│   │   ├── explore.tsx               # Discover
│   │   ├── trends.tsx                # Trends feed
│   │   ├── messages.tsx              # Messages
│   │   └── profile.tsx               # Profile
│   ├── (dashboard)/
│   │   ├── _layout.tsx
│   │   ├── index.tsx                 # Overview
│   │   ├── tickets.tsx
│   │   ├── orders.tsx
│   │   ├── saved.tsx
│   │   ├── following.tsx
│   │   ├── followers.tsx
│   │   ├── notifications.tsx
│   │   ├── calendar.tsx
│   │   ├── profile.tsx
│   │   ├── security.tsx
│   │   └── support.tsx
│   ├── event/
│   │   ├── [id].tsx                  # Event detail
│   │   ├── create.tsx
│   │   ├── edit.tsx
│   │   ├── payment.tsx
│   │   └── boost.tsx
│   ├── ticket/
│   │   ├── [id].tsx
│   │   ├── transfer.tsx
│   │   └── accept-transfer.tsx
│   ├── trend/
│   │   ├── [id].tsx
│   │   └── create.tsx
│   ├── message/
│   │   ├── [conversationId].tsx
│   │   └── new.tsx
│   ├── organizer/
│   │   ├── [id].tsx
│   │   ├── settings.tsx
│   │   ├── analytics.tsx
│   │   ├── events.tsx
│   │   ├── payouts.tsx
│   │   └── promo-codes.tsx
│   ├── user/
│   │   ├── [id].tsx
│   │   └── experiences.tsx
│   ├── admin/
│   │   ├── _layout.tsx
│   │   ├── index.tsx
│   │   ├── users.tsx
│   │   ├── organizers.tsx
│   │   ├── events.tsx
│   │   ├── finance.tsx
│   │   ├── faqs.tsx
│   │   ├── reviews.tsx
│   │   ├── trends.tsx
│   │   ├── payouts.tsx
│   │   ├── promos.tsx
│   │   └── payment-flags.tsx
│   └── static/
│       ├── terms.tsx
│       ├── privacy.tsx
│       ├── payment-policy.tsx
│       ├── contact.tsx
│       └── faq.tsx
├── src/
│   ├── api/                          # API functions
│   ├── components/                   # Reusable components
│   │   ├── ui/                       # UI primitives
│   │   ├── event/
│   │   ├── trend/
│   │   ├── ticket/
│   │   ├── message/
│   │   ├── organizer/
│   │   ├── user/
│   │   ├── home/
│   │   ├── admin/
│   │   └── shared/
│   ├── hooks/                        # Custom hooks
│   ├── store/                        # Zustand stores
│   ├── services/                     # Business logic
│   ├── utils/                        # Utilities
│   ├── theme/                        # Theme config
│   └── types/                        # TypeScript types
├── functions/                        # Cloud Functions
│   └── src/
├── app.json
├── eas.json
├── firebase.json
├── .env.example
└── package.json
```

## FIRESTORE DATA MODEL

Create these collections and subcollections:

### users/
```
{
  id: string (Firebase Auth UID),
  firstName: string,
  lastName: string,
  email: string,
  username: string | null,
  bio: string | null,
  avatar: string | null (URL),
  profilePic: string | null (Storage URL),
  isAdmin: boolean,
  dmPrivacyMode: boolean,
  status: string | null,
  lastSeenAt: Timestamp | null,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### organizers/
```
{
  id: string,
  userId: string (FK → users),
  businessName: string,
  businessEmail: string | null,
  businessWebsite: string | null,
  organizerImage: string | null (URL),
  tier: 'free' | 'pro' | 'elite',
  payoutMobileMoneyNumber: string | null,
  payoutBankName: string | null,
  payoutAccountNumber: string | null,
  payoutAccountName: string | null,
  authorizedEmails: string[],
  contactEmail: string | null,
  contactNumber: string | null,
  showLogoInTicket: boolean,
  description: string | null,
  facebookUrl: string | null,
  instagramUrl: string | null,
  twitterUrl: string | null,
  linkedinUrl: string | null,
  ticketInstructions: string | null,
  payoutFrequency: string | null,
  taxId: string | null,
  googleAnalyticsId: string | null,
  facebookPixelId: string | null,
  isVerified: boolean,
  ticketCustomBackground: string | null,
  ticketCustomLogo: string | null,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### events/
```
{
  id: string,
  eventName: string,
  category: string,
  organizerId: string (FK → organizers),
  location: string,
  venue: string | null,
  eventDate: Timestamp,
  startTime: string (HH:mm),
  endTime: string (HH:mm),
  description: string | null,
  ticketInstructions: string | null,
  eventImage: string | null,
  regularPrice: number | null,
  regularQuantity: number | null,
  vipPrice: number | null,
  vipQuantity: number | null,
  vvipPrice: number | null,
  vvipQuantity: number | null,
  isBoosted: boolean,
  boostedUntil: Timestamp | null,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### events/{eventId}/media/
```
{
  id: string,
  path: string (Storage path),
  type: 'image' | 'video',
  order: number,
  width: number | null,
  height: number | null,
  createdAt: Timestamp
}
```

### events/{eventId}/comments/
```
{
  id: string,
  userId: string (FK → users),
  parentId: string | null (FK → comments),
  comment: string,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### events/{eventId}/comments/{commentId}/likes/
```
{
  id: string,
  userId: string,
  createdAt: Timestamp
}
```

### events/{eventId}/views/
```
{
  id: string,
  ipAddress: string | null,
  createdAt: Timestamp
}
```

### ticket_purchases/
```
{
  id: string,
  userId: string | null (FK → users),
  eventId: string (FK → events),
  ticketType: string | null,
  quantity: number,
  total: number,
  baseTotal: number | null,
  serviceFee: number | null,
  platformFeePercent: number | null,
  totalBase: number | null,
  currency: string,
  baseCurrency: string | null,
  fxRate: number | null,
  fxSource: string | null,
  fxAt: Timestamp | null,
  phone: string | null,
  paymentMethod: string | null,
  flwRef: string | null,
  referenceId: string | null,
  externalId: string | null,
  status: 'pending' | 'paid' | 'failed',
  paidAt: Timestamp | null,
  promoCodeId: string | null,
  promoRedeemed: boolean,
  ticketBreakdown: { [ticketType]: { quantity: number, unitPrice: number, total: number } } | null,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### tickets/
```
{
  id: string,
  ticketPurchaseId: string (FK → ticket_purchases),
  eventId: string (FK → events),
  ticketCode: string (unique, 12 chars),
  ticketType: string,
  quantity: number,
  qrCodePath: string | null (URL),
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### ticket_transfers/
```
{
  id: string,
  ticketId: string (FK → tickets),
  senderId: string (FK → users),
  recipientEmail: string,
  status: 'pending' | 'accepted' | 'rejected' | 'cancelled',
  token: string (unique),
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### trends/
```
{
  id: string,
  userId: string (FK → users),
  eventId: string | null (FK → events),
  title: string,
  body: string,
  image: string | null,
  isSponsored: boolean,
  boostLevel: number,
  boostExpiresAt: Timestamp | null,
  location: string | null,
  interestTags: string[],
  isEditorsPick: boolean,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### trends/{trendId}/likes/
```
{
  id: string,
  userId: string,
  createdAt: Timestamp
}
```

### trends/{trendId}/comments/
```
{
  id: string,
  userId: string,
  parentId: string | null,
  comment: string,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### trends/{trendId}/media/
```
{
  id: string,
  path: string,
  type: 'image' | 'video',
  order: number,
  width: number | null,
  height: number | null,
  createdAt: Timestamp
}
```

### likes/
```
{
  id: string,
  eventId: string (FK → events),
  userId: string (FK → users),
  createdAt: Timestamp
}
```

### saved_events/
```
{
  id: string,
  eventId: string (FK → events),
  userId: string (FK → users),
  createdAt: Timestamp
}
```

### conversations/
```
{
  id: string,
  isGroup: boolean,
  name: string | null,
  eventId: string | null (FK → events),
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### conversations/{conversationId}/participants/
```
{
  id: string,
  userId: string,
  role: string | null,
  clearedAt: Timestamp | null,
  deletedAt: Timestamp | null,
  mutedUntil: Timestamp | null,
  archivedAt: Timestamp | null,
  pinnedAt: Timestamp | null,
  lastDeliveredAt: Timestamp | null,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### conversations/{conversationId}/messages/
```
{
  id: string,
  senderId: string,
  body: string | null,
  type: 'text' | 'image' | 'file' | 'location' | 'event',
  eventId: string | null,
  replyToId: string | null,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### messages/{messageId}/attachments/
```
{
  id: string,
  path: string,
  type: string,
  size: number | null,
  createdAt: Timestamp
}
```

### messages/{messageId}/reads/
```
{
  id: string,
  userId: string,
  readAt: Timestamp,
  createdAt: Timestamp
}
```

### messages/{messageId}/deliveries/
```
{
  id: string,
  userId: string,
  deliveredAt: Timestamp,
  createdAt: Timestamp
}
```

### messages/{messageId}/reactions/
```
{
  id: string,
  userId: string,
  emoji: string,
  createdAt: Timestamp
}
```

### users/{userId}/notifications/
```
{
  id: string,
  title: string,
  message: string,
  type: 'info' | 'success' | 'warning',
  relatedId: string | null,
  relatedType: string | null,
  actionUrl: string | null,
  readAt: Timestamp | null,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### promo_codes/
```
{
  id: string,
  code: string,
  discountType: 'percentage' | 'fixed',
  discountAmount: number,
  eventId: string | null,
  organizerId: string,
  usageLimit: number | null,
  usedCount: number,
  expiresAt: Timestamp | null,
  status: boolean,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### payout_requests/
```
{
  id: string,
  organizerId: string,
  amount: number,
  status: 'pending' | 'processing' | 'completed' | 'rejected',
  notes: string | null,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### payment_flags/
```
{
  id: string,
  ticketPurchaseId: string,
  reason: string,
  status: 'open' | 'resolved',
  resolvedAt: Timestamp | null,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### experiences/
```
{
  id: string,
  userId: string,
  mediaPath: string,
  mediaType: 'image' | 'video',
  caption: string | null,
  expiresAt: Timestamp,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### experiences/{experienceId}/views/
```
{
  id: string,
  userId: string,
  createdAt: Timestamp
}
```

### user_follows/
```
{
  id: string,
  followerId: string,
  followingId: string,
  createdAt: Timestamp
}
```

### organizer_followers/
```
{
  id: string,
  organizerId: string,
  userId: string,
  createdAt: Timestamp
}
```

### organizer_members/
```
{
  id: string,
  organizerId: string,
  userId: string,
  role: 'owner' | 'admin' | 'editor' | 'viewer',
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### waitlists/
```
{
  id: string,
  eventId: string,
  userId: string,
  createdAt: Timestamp
}
```

### reviews/
```
{
  id: string,
  userId: string,
  eventId: string | null,
  rating: number | null,
  comment: string | null,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### contacts/
```
{
  id: string,
  name: string,
  email: string,
  phone: string | null,
  message: string,
  createdAt: Timestamp
}
```

### faqs/
```
{
  id: string,
  question: string,
  answer: string,
  order: number,
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### newsletter_subscriptions/
```
{
  id: string,
  email: string (unique),
  createdAt: Timestamp,
  updatedAt: Timestamp
}
```

### user_blocks/
```
{
  id: string,
  blockerId: string,
  blockedId: string,
  createdAt: Timestamp
}
```

## SCREENS TO BUILD (30+ Screens)

### 1. Login Screen
- Email/password input
- Google Sign-In button
- "Forgot Password" link
- "Create Account" link
- Validation: email format, password min 8 chars
- Navigate to: Home (after login), Signup, Forgot Password

### 2. Signup Screen
- First name, last name, email, password, confirm password
- Google Sign-In button
- Validation: all required, email format, password min 8, passwords match
- After signup: send email verification, navigate to login

### 3. Forgot Password Screen
- Email input
- Send reset link button
- Success message: "Check your email"
- Navigate to: Login

### 4. Reset Password Screen
- Token from URL (deep link)
- New password, confirm password
- Validation: password min 8, match
- Navigate to: Login (after success)

### 5. Email Verification Screen
- "Verify your email" message
- Resend verification button (rate limited: 6/1min)
- "Didn't receive email?" help
- Auto-check verification status every 5 seconds
- Navigate to: Home (after verified)

### 6. Homepage
- Hero section: Top event (most liked, upcoming)
- Category list (horizontal scroll)
- Top organizers (horizontal scroll)
- Upcoming events grid (paginated, 10 per page)
- Newsletter signup section
- Search bar at top
- Pull-to-refresh
- Skeleton loading states
- Empty state: "No upcoming events"

### 7. Explore/Discover
- Curated event collections
- "Trending near you" section
- "Editor's picks" section
- "Sponsored" section
- Search bar
- Filter chips (category, date, location)
- Pull-to-refresh
- Infinite scroll pagination

### 8. Event Detail
- Media gallery (swipeable images/videos, fullscreen)
- Event name, date, time, location, venue
- Description
- Ticket selector (Regular/VIP/VVIP with quantity pickers)
- Pricing breakdown (base price, discount, service fee, total)
- Promo code input
- "Buy Ticket" button → Payment screen
- "Like" button (heart, toggle)
- "Save" button (bookmark, toggle)
- "Share" button
- "Join Waitlist" (if sold out)
- Organizer info (clickable → organizer profile)
- Comments section
- Similar events section
- "Also bought" section
- Record view (increment counter)
- Sold-out badge display

### 9. Payment/Checkout
- Order summary (ticket types, quantities, prices)
- Promo code application
- Discount display
- Service fee breakdown
- FX conversion display (optional currency selector)
- Total to pay
- Email input (pre-filled)
- Phone input
- Full name input
- "Pay with Flutterwave" button
- Loading state: "Initializing payment..."
- Error state: "Payment failed. Please try again."
- Redirect to Flutterwave WebView

### 10. Payment Callback
- Handle deep link callback from Flutterwave
- Success state: Tickets generated, QR codes, "View Tickets" button
- Failure state: "Payment failed. Try again."
- Verification loading state
- In-app notification created

### 11. My Tickets
- List of purchased tickets
- Each item: event name, date, ticket type, quantity, status badge
- "View Ticket" button → Ticket detail
- Pull-to-refresh
- Empty state: "No tickets yet"

### 12. Ticket Detail
- QR code display (large, centered)
- Ticket code
- Event name, date, time, location
- Purchaser name
- Ticket type and quantity
- "Download PDF" button
- "Transfer Ticket" button
- "View Event" button
- Share button (share QR code image)

### 13. Transfer Ticket
- Recipient email input
- "Send Transfer" button
- Confirmation message
- "Cancel Transfer" button (if pending)
- Validation: valid email, not self
- Loading state: "Sending transfer..."
- Error state: "Transfer failed."

### 14. Accept Transfer (Deep Link)
- Transfer details (event, ticket type)
- "Accept Transfer" button
- Must be logged in (or prompted to create account)
- Success: ticket added to account
- Error: expired/invalid token

### 15. Dashboard Overview
- Summary cards: Saved events count, Tickets count, Following count
- Recent activity feed
- Quick action buttons (View Tickets, Saved Events, etc.)
- Unread notifications badge
- Pull-to-refresh
- Skeleton loading

### 16. My Orders
- List of all purchases (pending, paid, failed)
- Each item: order reference, event, amount, status, date
- "View Details" button → Ticket detail (if paid)
- Pull-to-refresh
- Empty state: "No orders yet"

### 17. Saved Events
- Grid of saved events
- Each item: event image, name, date, location
- "Remove Save" button
- "View Event" button
- Pull-to-refresh
- Empty state: "No saved events"

### 18. Following
- Tab: Organizers (list of followed organizers)
- Tab: Users (list of followed users)
- "Unfollow" button each
- "View Profile" button
- Pull-to-refresh
- Empty state: "Not following anyone"

### 19. Notifications
- List of notifications (title, message, time, type icon)
- "Mark as Read" (swipe or tap)
- "Mark All Read" button
- Tap to navigate (action URL)
- Notification type icons (info=blue, success=green, warning=orange)
- Pull-to-refresh
- Empty state: "No notifications"

### 20. Calendar
- Monthly calendar view
- Event dots on dates with events
- Tap date → show events for that date
- Event list below calendar
- "View Event" button
- Empty state: "No events on this date"

### 21. Profile (Edit)
- Profile picture (changeable)
- First name, last name
- Username
- Bio
- "Save" button
- Validation: name required, username unique
- Image picker with camera option

### 22. Security Settings
- Current password input
- New password input
- Confirm password input
- "Update Password" button
- Validation: current password correct, new password min 8, match
- Biometric login toggle (optional)

### 23. Support
- Contact form (name, email, phone, message)
- FAQ link
- Terms, Privacy, Payment Policy links
- "Send" button

### 24. User Profile (Public)
- Profile picture, name, bio
- Follower/following counts
- "Follow/Unfollow" button
- "Message" button
- User's trends list
- User's experiences (stories) at top
- Pull-to-refresh

### 25. Trends Feed
- Infinite scroll feed
- Each trend: user avatar/name, title, body, media, action buttons
- Like button with count
- Comment button with count
- Share button
- "Sponsored" badge
- "Editor's Pick" badge
- Pull-to-refresh
- Skeleton loading
- Empty state: "No trends yet"

### 26. Create Trend
- Title input
- Body text input
- Media picker (up to 5 images/videos)
- Link to event (search events)
- Interest tags
- Location tag
- "Post" button
- Validation: title required, body required
- Upload progress indicator

### 27. Trend Detail
- Full trend post
- Media viewer (fullscreen gallery)
- Comments section (threaded)
- Like/unlike comment
- "Reply" button on comments
- Event link (if linked)
- Share button

### 28. Messages (Conversation List)
- List of conversations
- Each item: other user avatar/name, last message preview, time, unread count
- "New Message" button
- Swipe to archive/mute/delete
- Pull-to-refresh
- Empty state: "No conversations"

### 29. Conversation Thread
- Message bubbles (sent=right, received=left)
- Text, image, file, location, event message types
- Delivery status icons (sent=✓, delivered=✓✓, seen=blue ✓✓)
- Message input with: text, attachment, location, event share, emoji
- Reply to message (swipe or tap)
- Typing indicator
- "Load earlier" pagination
- Conversation info (participants, mute, clear, delete)
- Block user option

### 30. New Conversation
- Search users
- Select user → start conversation
- Or: Select event → create group chat
- Validation: cannot message blocked users

### 31. Organizer Profile (Public)
- Organizer name, image, description
- Social links (Facebook, Instagram, Twitter, LinkedIn)
- Follower count
- "Follow/Unfollow" button
- Events list (upcoming)
- "View Website" button
- Contact info

### 32. Organizer Settings
- Business name, email, website
- Description
- Social links
- Logo image
- Payout info (mobile money, bank account)
- Branding (ticket background, logo)
- "Save" button
- Validation: business email format

### 33. Organizer Analytics
- Summary cards: Total revenue, Tickets sold, Events count, Available balance
- Sales chart (last 30 days)
- Popular events list
- Promo codes list (create, toggle)
- "Request Payout" button
- Payout history
- Pull-to-refresh

### 34. Create/Edit Event
- Event name, category, location, venue
- Date/time picker
- Description
- Ticket instructions
- Media upload (up to 5, image/video)
- Ticket types section: Regular/VIP/VVIP price and quantity
- "Save" button
- Validation: required fields, end time > start time, media sizes
- Upload progress indicators

### 35. Boost Event
- Boost plan selection (different levels/durations/prices)
- Plan cards with features
- "Select Plan" button
- Payment via Flutterwave
- "Boosted" badge on active events

### 36. Admin Dashboard
- Metric cards: Total users, Total organizers, Total events, Total revenue
- Quick links to management sections
- Pull-to-refresh

### 37. Admin Management (Users, Organizers, Events, etc.)
- List with search
- Action buttons (Delete, Verify, Edit, etc.)
- Confirmation dialogs for destructive actions
- Pull-to-refresh
- Pagination
- Empty state: "No data"

### 38. Experiences (Stories)
- Horizontal strip at top of feed
- User avatars with ring (active story)
- Tap → story viewer (fullscreen, swipeable)
- 24h expiry indicator
- "Add Story" button (own profile)
- View tracking

### 39. Static Pages
- Terms of Service
- Privacy Policy
- Payment Policy
- FAQ (accordion list)
- Contact Form

## NAVIGATION FLOW

```
App Launch
  ├── Check Auth State (Firebase Auth)
  │   ├── Not Logged In → (auth)/login
  │   │   ├── login → (tabs)
  │   │   ├── signup → login
  │   │   ├── forgot-password → login
  │   │   └── google OAuth → (tabs)
  │   │
  │   ├── Logged In, Not Verified → (auth)/verify-email
  │   │   └── After verification → (tabs)
  │   │
  │   └── Logged In, Verified → (tabs)
  │       ├── Home Tab → event/[id], event/payment, event/boost
  │       ├── Explore Tab → event/[id]
  │       ├── Trends Tab → trend/[id], trend/create
  │       ├── Messages Tab → message/[conversationId], message/new
  │       └── Profile Tab → (dashboard)/*, user/[id], organizer/[id], organizer/settings, organizer/analytics, ticket/[id], ticket/transfer, admin/*
  │
  └── Deep Links
      ├── flutterwave/callback → event/callback
      ├── ticket/transfer/accept/{token} → ticket/accept-transfer
      ├── reset-password/{token} → (auth)/reset-password
      └── verify-email/{id}/{hash} → (auth)/verify-email
```

## AUTHENTICATION FLOW

1. **Registration**
   - User enters email, password, name
   - Firebase Auth: createUserWithEmailAndPassword
   - Send email verification (sendEmailVerification)
   - Create user document in Firestore `users/{uid}`
   - Navigate to email verification screen

2. **Login**
   - User enters email, password
   - Firebase Auth: signInWithEmailAndPassword
   - Check emailVerified; if not, navigate to verification
   - Update lastSeenAt in Firestore
   - Navigate to Home

3. **Google Sign-In**
   - Google Sign-In prompt
   - Firebase Auth: signInWithCredential (Google credential)
   - If new user: create Firestore user document
   - Navigate to Home

4. **Forgot Password**
   - User enters email
   - Firebase Auth: sendPasswordResetEmail
   - Show success message

5. **Password Reset**
   - Deep link with oobCode
   - Firebase Auth: confirmPasswordReset(oobCode, newPassword)
   - Navigate to Login

6. **Logout**
   - Firebase Auth: signOut
   - Clear Zustand stores
   - Navigate to Login

## BUSINESS RULES TO IMPLEMENT

1. **Event Visibility:** Only show upcoming events (eventDate > now, or eventDate = today and endTime >= now)
2. **Event Sorting:** Boosted first, then by likes count, then by creation date
3. **Sold Out:** An event is sold out when total paid tickets >= total quantity (regular + vip + vvip)
4. **Ticket Pricing:** Service fee = tier-based (Free: 5%, Pro: 3% + fixed, Elite: 1% + fixed)
5. **Promo Codes:** Percentage or fixed discount, applied before service fee, validated by organizer/event, usage limit, expiration
6. **FX Conversion:** Multi-currency support, rates cached for 60 minutes, fallback to 1:1 if provider fails
7. **Payment Verification:** Check tx_ref, amount, and currency match exactly
8. **Ticket Transfer:** Unique token, pending → accepted/rejected/cancelled, 48h expiry
9. **Trend Scoring:** Likes*10 + recent purchases*50 + boost*1000 - time decay*0.1, multiplied by organizer tier multiplier
10. **Waitlist:** Users can join/leave, organizer can send offers
11. **Organizer Payouts:** Available balance = total earnings - total paid out, admin approval required
12. **Messaging:** Blocked users cannot message, DM privacy mode respected, event group chats for ticket holders only
13. **Experiences:** Auto-expire after 24 hours, track views

## CLOUD FUNCTIONS TO CREATE

### 1. processPayment (Callable Function)
- Input: eventId, ticketSelections, promoCode, currency, email, phone, name
- Validate inputs
- Calculate pricing (EventCheckoutPricing equivalent)
- Create pending TicketPurchase in Firestore
- Initialize Flutterwave payment
- Return payment link

### 2. handlePaymentCallback (HTTP Function)
- Handle Flutterwave redirect
- Verify transaction with Flutterwave API
- Check amount, currency, tx_ref match
- Update TicketPurchase status to 'paid'
- Generate QR codes for each ticket
- Create Ticket documents
- Create in-app notifications
- Send email notification
- Send WhatsApp notification (Twilio)
- Increment promo code usage
- Return redirect URL

### 3. sendTicketEmail (Firestore Trigger: onCreate tickets)
- Get ticket purchase and event data
- Generate PDF ticket
- Send email via SendGrid/Mailgun
- Log success/failure

### 4. sendTicketWhatsApp (Firestore Trigger: onCreate tickets)
- Get ticket purchase, event, and user data
- Send WhatsApp message via Twilio
- Log success/failure

### 5. updateTrendingScores (Scheduled: every 15 min)
- Query all trends
- Calculate trending score for each
- Update score field (or reorder in feed)
- Clean up expired boosts

### 6. cleanupExpiredExperiences (Scheduled: every hour)
- Query experiences where expiresAt < now
- Delete expired experiences and their media
- Delete associated view documents

### 7. sendNotification (Firestore Trigger: onCreate notifications)
- Get user's FCM token
- Send push notification via FCM
- Handle token refresh

### 8. processPayout (Callable Function)
- Validate organizer balance
- Create PayoutRequest document
- Send notification to admin
- (Admin approves via admin dashboard)

### 9. validatePromoCode (Callable Function)
- Input: code, eventId, organizerId
- Check code exists, active, not expired, not maxed out
- Check applicable to event/organizer
- Return discount amount and type

### 10. getFxQuote (Callable Function)
- Input: amount, fromCurrency, toCurrency
- Fetch rate from exchangerate.host or fallback
- Cache for 60 minutes
- Return converted amount

### 11. processTransfer (Callable Function)
- Input: ticketId, recipientEmail
- Validate ticket ownership
- Create TicketTransfer with unique token
- Send email to recipient with transfer link
- Return transfer details

### 12. processBoost (Callable Function)
- Input: eventId, planId
- Initialize Flutterwave payment for boost
- On success: update event.isBoosted, event.boostedUntil
- Return payment link

## PUSH NOTIFICATIONS (FCM)

### Notification Types
1. **New Message** - "You have a new message from {user}"
2. **Ticket Confirmed** - "Your tickets for {event} are ready!"
3. **Ticket Sale** - "Someone just purchased {quantity} ticket(s) for {event}"
4. **Transfer Received** - "{user} sent you a ticket for {event}"
5. **Special Offer** - "{organizer} sent you a special offer for {event}"
6. **Event Reminder** - "{event} is tomorrow!"
7. **New Follower** - "{user} started following you"

### Implementation
- Request notification permissions on first launch
- Get FCM token on login
- Save token to Firestore `users/{uid}/fcmTokens/{token}`
- Handle token refresh
- Handle notification tap → deep link to relevant screen
- Handle data-only notifications (for chat messages)

## OFFLINE SUPPORT

### Strategy
1. **Firestore Persistence:** Enable offline persistence for automatic caching
2. **React Query Cache:** Set staleTime based on data type (events: 5min, trends: 2min, messages: real-time)
3. **Optimistic Updates:** For likes, comments, messages, follows
4. **Offline Queue:** Queue mutations when offline, retry when online (NetInfo)
5. **Local Storage:** Cache user preferences, last viewed data

### Data Types
- **Read-only (can be cached):** Events, trends, organizers, user profiles, FAQs
- **Write-critical (must be online):** Payments, ticket purchases, transfers
- **Write-friendly (can be queued):** Likes, comments, messages, follows, saves

## UI/UX REQUIREMENTS

### Theme
- Primary color: #4F46E5 (Indigo)
- Secondary color: #10B981 (Emerald)
- Background: #FFFFFF (light), #1F2937 (dark)
- Surface: #F9FAFB (light), #374151 (dark)
- Text: #111827 (light), #F9FAFB (dark)
- Error: #EF4444
- Warning: #F59E0B
- Success: #10B981
- Skeleton: #E5E7EB

### Typography
- Headings: Inter Bold (28px, 24px, 20px)
- Body: Inter Regular (16px)
- Caption: Inter Regular (14px, 12px)
- Button: Inter SemiBold (16px)

### Animations
- Screen transitions: slide (iOS), fade (Android)
- Like button: scale bounce
- Card entrance: fade-in + slide-up
- Pull-to-refresh: standard spinner
- Loading: skeleton shimmer
- Success: checkmark animation (Lottie)
- Error: shake animation
- Message send: slide-up bubble
- Story viewer: progress bar, swipe

### Loading States
- Lists: 3-5 skeleton cards
- Detail: full skeleton layout
- Profile: avatar skeleton + text lines
- Button: spinner inline
- Full page: centered spinner

### Empty States
- Events: "No events found" + illustration + "Browse Categories" button
- Tickets: "No tickets yet" + illustration + "Explore Events" button
- Trends: "Be the first to post!" + illustration + "Create Trend" button
- Messages: "No conversations" + illustration + "Start Chatting" button
- Notifications: "All caught up!" + illustration
- Search: "No results for '{query}'" + illustration

### Error States
- Network error: "No internet connection" + "Retry" button
- Server error: "Something went wrong" + "Try again" button
- Auth error: "Session expired" + "Log in again" button
- Validation errors: inline field errors with red border
- 404: "Not found" + "Go Home" button

## PERFORMANCE REQUIREMENTS

1. **Image Optimization:** Resize images to max 1200px before upload, compress JPEG to 80% quality
2. **List Performance:** Use FlashList (from Shopify) for all lists, with estimatedItemSize
3. **Pagination:** Firestore cursor-based pagination, 10-20 items per page
4. **Caching:** React Query staleTime, gcTime, Firestore persistence
5. **Bundle Size:** Code splitting with Expo Router, lazy load screens
6. **Memory:** Limit image cache to 50MB, clear on low memory warning
7. **Startup:** Show splash screen, preload auth state, defer non-critical data

## SECURITY REQUIREMENTS

1. **Firestore Security Rules:**
   - Users: read own document, write own document
   - Events: read all, write only if organizer owner/admin
   - Tickets: read own tickets, write on payment callback
   - Messages: read/write if participant of conversation
   - Admin: read/write only if isAdmin=true

2. **Firebase Auth:**
   - Enforce email verification for sensitive operations
   - Rate limiting on auth functions
   - App Check enabled

3. **Data Validation:**
   - All inputs validated with Zod schemas
   - Cloud Functions validate all incoming data
   - Firestore rules enforce data structure

## DEVELOPMENT ORDER

Build the application in this exact order:
1. Project setup, Firebase config, auth
2. Navigation, theme, UI components
3. Homepage, events list, event detail
4. User dashboard, profile, settings
5. Ticket purchasing, payments
6. Ticket management, transfers
7. Trends feed, create trends
8. User profiles, follows, experiences
9. Organizer tools, analytics, payouts
10. Real-time messaging
11. Admin dashboard
12. Notifications, offline support
13. Polish, animations, testing

## IMPORTANT NOTES

- Use Firebase Emulator for local development and testing
- Implement proper error handling at every layer
- Use TypeScript strict mode
- Write unit tests for all services and hooks
- Follow React Native performance best practices
- Support both iOS and Android from day one
- Use semantic versioning for releases
- Document all API functions and components
- Handle all edge cases (empty data, errors, loading, offline)
- Test on real devices before release
```

---

## END OF MIGRATION SPECIFICATION DOCUMENT

**Total Sections:** 27  
**Total Screen Definitions:** 30+  
**Total Database Tables/Collections:** 40+  
**Total API Endpoints:** 150+ (original) → 30+ Cloud Functions + Firestore queries  
**Total Business Rules:** 50+  
**Estimated Development Time:** 18 weeks (4.5 months)  
**Team Size:** 2-3 developers (1 React Native, 1 Backend/Cloud Functions)  

This document is the complete specification for rebuilding the Akavaako Event Ticketing Platform as a React Native + Firebase mobile application. The final section (Section 27) contains the MASTER REACT NATIVE REBUILD PROMPT that can be given to another AI agent to begin the implementation.