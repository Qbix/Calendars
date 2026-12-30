# Calendars Plugin

Events, recurring schedules, service availabilities, reminders, and calendar exports for the Qbix platform. Calendars builds on Streams, Places, and Assets to provide a complete event lifecycle — creation with location and payment, RSVP with going states, recurring event generation, availability-based booking, CSV import, WebRTC teleconferencing, livestream integration, reminders, and ICS/GCal export.

## Core Concepts

### Events

A `Calendars/event` stream represents a scheduled happening with a start time, end time, location, and participant list. Events are extended via the `Calendars_Event` class (stored in `calendars_event` table) which caches denormalized interests and location JSON for efficient querying.

Key event attributes (stored in stream `attributes`): `startTime` (unix timestamp), `endTime`, `timezoneName`, `venue`, `communityId`, `peopleMin`, `peopleMax`, `labels` (access restriction), `teleconference` (boolean), `payment` (type/amount/currency), `eventUrl`, `ticketsUrl`, `contact`, `userId` (creator).

Events are related to their community's `Calendars/calendar/main` category stream via `Calendars/events` relation type, with `weight` set to `startTime` for chronological ordering. They can also be related to Places/location streams, interest streams, Places/area streams, and Places/nearby streams for geographic discovery.

### Going States

The `Calendars_Event::going()` method is the central RSVP mechanism. Each participant's going state is stored in `Streams_Participant.extra.going` with three values:

`yes` — User is confirmed attending. Checks `peopleMax` capacity, handles payment if required, subscribes to the event stream, and grants the `registered` participant role.

`maybe` — User is interested but not committed. Used as an intermediate state when payment is required but not yet completed. Grants the `requested` participant role.

`no` — User declines. Leaves the event stream, unrelates any related participant streams (pets, equipment), unsubscribes from the recurring category, and revokes roles.

Participant roles follow grouped exclusion: `(rejected, requested, registered)` and `(attendee, arrived)` are groups where granting one revokes siblings.

### Payment Integration

Events can require payment via the `payment` attribute with `type` = "required" or "optional". When `going('yes')` is called on a paid event, the system calls `Assets::pay()`. If the user has sufficient credits, payment succeeds immediately and going is set to "yes". If not, going is set to "maybe" with a `paymentIntent` attached, and the user is prompted to buy credits. The `Calendars/after/Assets_credits_spend` hook then upgrades going from "maybe" to "yes" after successful payment.

Publishers and admins (roles in `Calendars.events.admins`) bypass payment.

### Related participants

A customer can register a child, a pet or anyone else who takes a place, and those related participants are streams, not users. They may come along, or the customer may only leave them, as at a daycare (see Drop-off below). A related participant is a stream of type `Calendars/relatedParticipant` that the customer publishes: the title is the name and the `kind` attribute is a key of the label set that applies (see Labels below; `child`, `pet` and `other` by default). Booking relates it to the event with the relation type `Calendars/relatedParticipant`. Each related participant is charged like a seat and counts against `peopleMax`, and cancelling unrelates every related participant and refunds their seats with the booking.

Related participants are off until a site turns them on by adding an entry for the type to the `Assets/service/relatedParticipants` config (see Configuration). An availability offers them only when its `relatedParticipants` attribute is true or it has labels of its own. The reservation sheet then shows the `Calendars/relatedParticipants` tool, which lists the customer's saved related participants with a tick box for each and lets them add one. The event page opens the same tool in a dialog when the customer taps the related participants row, so a related participant can be added to a booking that is already paid; only the added seats are charged. A related participant that is booked on an event that has not started cannot be removed from the saved list, and cannot be taken off a paid booking either, because the charge for the seat stays with the host. Cancel the booking and book again to change who is registered.

`Calendars/relatedParticipants` is the endpoint. GET fills the slot `relatedParticipants` with the user's saved related participants and the slot `relatedParticipantLabels` with the labels that apply (pass `publisherId` and `streamName` of an event, availability or service to get that one's, otherwise the site default). POST with `name` and `kind` saves one, with the same optional `publisherId` and `streamName` to say which kinds are allowed, and POST with `remove` set to a stream name removes one. `Calendars_RelatedParticipants` is the class behind it.

#### Labels

What a customer reads is a label, such as Kids, Pets or Pioneers, and the organizer chooses it. A label set is a map from a kind (a lower case word, at most 24 characters) to `{singular, plural, icon, priceFactor, max}`, kept in the stream attribute `relatedParticipantLabels` of a service, an availability or an event. `Calendars_RelatedParticipants::labels($stream)` returns the set that applies: the event's own, then its availability's, then the service's, then the site default in the config `Calendars/relatedParticipants/labels`, then the default built into the class (Kid/Kids, Pet/Pets, Guest/Guests). The first non-empty set wins whole; sets are not merged. A new availability copies its service's set and a new event copies its availability's (`Calendars_RelatedParticipants::copyDown`, called by `Calendars_Availability::createEvents` and when an availability is related to a service), so each level can change without touching the one above. Only a set an organizer made is copied, so a stream with none keeps following the site default. `normalizeLabels()` cleans a set that comes from a form: a key must match `[a-z][a-z0-9_]{0,23}`, names lose markup and are cut at 30 characters, a missing plural is the singular and an s, `priceFactor` is 1, 0.5 or 0, `max` is 1 to 20 or null, and a set has at most eight kinds.

The tool and the event page use the words of the set. With one kind they name it: "Booking for Kids?", "Add Kid", "Kid's name", "You have not registered any kids yet". With several the heading is "Booking for someone else?". With several they ask which kind and use general words ("guests"). A saved related participant whose kind the set does not offer is left out of the list, unless it is already paid for. `priceFactor` and `max` are enforced. A related participant of a kind with `priceFactor` 0.5 is charged half of the seat price, rounded to two decimals, and one of a kind with `priceFactor` 0 is not charged and is not refunded; a kind that is not in the set counts as a full seat. A booking, or a related participant added later, that would put more than `max` of one kind on the event is refused with `Q_Exception_WrongValue`, as is a kind the set does not offer. The quote, the payment check in `Calendars_Availability::createEvents`, `Calendars_Event::going`, the `Streams/relateTo` hook for later additions and the attendance refund all price a booking through `Calendars_RelatedParticipants::seatFactor`. The sheet and the dialog show "half price" or "free" beside such a kind and stop a tick that goes over the most.

#### Editing the labels

The tool `Calendars/relatedParticipantLabels` edits a set and a drop-off setting. It has a choice between "same as the one above" and "my own words", and in the second a row for each kind with an icon, the singular and plural names, a price (full, half or free) and the most per booking, up to eight kinds. It does not save anything: the form that holds it reads `value()` (`{labels, dropOff}`, both null when the stream follows the one above) or `fields()` (the request fields `relatedParticipantLabels`, a JSON string that is always sent so that going back to "same as" removes the stream's own set, and `dropOff`, `'true'` or `'false'`) when it saves. `inheritFrom(stream, from)` shows what applies when there is no set of its own.

It is placed in the service dialog (the Assets plugin's `Assets/service/preview` tool, when the Calendars tool is registered), in step four of the availability composer and in the privacy step of the event composer. `Calendars_Availability::aggregate` and `Calendars_Event::create` accept `relatedParticipantLabels` and `dropOff` and write them with `Calendars_RelatedParticipants::applySettings`, which normalizes the set; an empty set removes both attributes.

#### Drop-off

With the attribute `dropOff` on a service, availability or event, the customer takes no place and pays nothing for themselves. Only the related participants they register are counted and priced, and at least one must be registered to book (`Q_Exception_RequiredField` otherwise; the host and admins are not held to it). The nearest stream that has the attribute decides, even when it is `false`, and the config `Calendars/relatedParticipants/dropOff` applies when none has it, with `false` as the default. The customer tool asks for the slot `relatedParticipantDropOff` of the endpoint, shows a note under its heading, and the sheet keeps Continue disabled until one is ticked. `peopleMax` is checked against the related participants alone, and `Calendars_Event::seatsTaken` counts no places for the customers. `Calendars_Event::fullyPaid` says whether a customer has paid what their booking costs, which `Assets_Credits::getPaymentsInfo` cannot say for a booking that costs less than one seat.

#### The host's view

The attendance sheet (the `Calendars/attendance` tool, opened from the event page by an admin and served to admins and screeners only) lists under each customer the related participants they registered, one line for each kind in the order of the labels, such as "Kid: Mia" and "Pets: Biscuit, Pip", using the singular when there is one and the plural otherwise. A line above the list counts them for the people who are going ("Registered: 1 Kid, 2 Pets", or "Left here:" on a drop-off event). The search box finds a customer by the name of someone they registered. `Calendars_Attendance::people()` adds `relatedParticipants` to each person (`Calendars_RelatedParticipants::grouped()` builds it), `Calendars_Attendance::relatedTotals()` makes the counts, and the `attendance` slot returns them as `relatedTotals` next to `dropOff`. A related participant whose stream has been closed is left out. Checking in a customer does not check in their related participants.

The labels are not under `Assets/service/relatedParticipants` because that config is read as a map of stream types by the Assets and Calendars code, and an extra key there would be taken for one.

If paying for the related participants fails, the ones that were just related are unrelated again, so a failed top-up leaves the booking as it was. When the payment cannot be completed in the same request, the user is set to `maybe` and the related participants stay related, the same pending-payment state a booking without related participants goes through. After related participants are added, the event `Calendars/event/relatedParticipants` fires with `event`, `userId` and `added`.

### Cancellation and Refunds

Cancelling is `going('no')`, which leaves the event stream. By default it refunds everything that was paid and not already given back (for example a group discount refunded earlier) until the event starts. Once the event has started nothing is refunded. A host who closes the event refunds every participant in full whatever the schedule says.

A host can keep part of the payment for late cancellations with a cancellation schedule, a list of tiers such as `[{"hoursBefore": 48, "percent": 100}, {"hoursBefore": 24, "percent": 50}]`. Cancelling at least `hoursBefore` hours before the start refunds `percent` percent, the tier with the largest `hoursBefore` that the cancellation still qualifies for applies, and cancelling later than every tier refunds nothing. The schedule is read from the event's `cancellationSchedule` attribute, then the service's, then the `Calendars.cancellation.schedule` config. There is none by default, so a site that does nothing keeps the full refund.

The event tool asks `Calendars/cancellation/preview` (slot `preview`, fields `publisherId` and `eventId`) before it cancels. The answer has `paid`, `refund`, `fee`, `percent` and `scheduled`. When there is a fee, the customer sees what is refunded and what stays with the host, and chooses between "Cancel anyway" and "Keep my booking". A cancellation that refunds nothing is still recorded in the ledger, because that row is what makes a later booking of the same event pay again. Booking again after cancelling is charged at the price quoted at that time.

### Recurring Events

`Calendars/recurring` streams serve as category streams that group recurring instances of the same event. When an event is made recurring via `Calendars_Recurring::makeRecurring()`, a `Calendars/recurring` stream is created with `period` (e.g. "weekly") and `days` (e.g. `{"Mon": [], "Wed": [["9:00","10:00"]], "Fri": []}`) stored in attributes.

Each participant in the recurring category has their own day/time-slot preferences stored in `Streams_Participant.extra`: `period`, `days` (which days they attend), `startDate`, `endDate`, and `relatedParticipants`. This per-participant customization means different users can attend different days of the same recurring series.

`Calendars_Recurring::calculateTime()` computes the next occurrence timestamp given the current time and recurring rules. The `recurring.php` cron script creates future event instances from recurring categories.

### Availabilities

`Calendars/availability` streams define bookable time slots linked to an `Assets/service` template. An availability specifies which days and times are available (`timeSlots` attribute, keyed by weekday abbreviation with arrays of `[startTime, endTime]` pairs), a location (via Places), capacity limits (`peopleMin`, `peopleMax`), and payment configuration inherited from the service template.

`Calendars_Availability::aggregate()` creates or updates an availability. `Calendars_Availability::createEvents()` generates actual `Calendars/event` streams from the availability's time slots, relates them to the availability and its recurring category, and handles payment checking and staff auto-joining.

The availability→service→event chain: `Assets/service` (template) → `Calendars/availability` (schedule) → `Calendars/event` (individual booking).

### Calendars

`Calendars/calendar` streams serve as community event directories. Each community has a `Calendars/calendar/main` stream where events are related with `startTime` as the relation weight. Each user has a personal `Calendars/user/calendar` stream.

### Reminders

`Calendars/reminders` streams act as notification channels. Configurable reminder intervals (default: 5min, 1hr, 2hr, 5hr, 24hr) are defined in `Calendars.event.reminders`. The `reminders.php` cron script posts `Calendars/reminder` messages at the configured intervals before each event's start time. Users subscribe to their `Calendars/user/reminders` stream to receive these.

### Teleconferencing & Livestreaming

Events can include a WebRTC room (via `Media_WebRTC::scheduleOrUpdateRoomStream()`) related via `Calendars/event/webrtc`, or a livestream related via `Media/livestream`. When a teleconference starts or stops, `Media_WebRTC::postEventMessage()` posts notification messages (`Calendars/event/webrtc/started`, `Media/livestream/started`, etc.) to the event stream.

### CSV Import

`Calendars_Event::import()` bulk-creates events from CSV data (via a task stream). Required fields: `event_title`, `interest`, `venue_address`, `start_time`. Optional: `end_time`, `venue_name`, `venue_area`, `event_main_url`, `event_image_url`, `contact`, `event_description`, `tickets_url`, `speaker`, `leader`. Duplicate detection compares title + location + startTime.

### ICS & GCal Export

Routes serve calendar data in standard formats: `{publisherId}/{eventId}/{method}.gcal` (Google Calendar link), `{publisherId}/{eventId}/{method}.ics` (iCalendar file), and `Calendars/personal/{userId}.ics` (full personal calendar feed, capability-protected). `Calendars_Event::recurrenceRule()` generates RRULE strings for recurring events.

### Holidays

Per-country holiday JSON files in `config/holidays/{CC}.json` (120+ countries). Used for calendar display and event scheduling awareness.

## Database Schema

### calendars_event (extends Calendars/event streams)
```
publisherId  varbinary(31)   PK
streamName   varbinary(255)  PK
interests    varchar(2046)   NULL  — JSON array of related interest streams
location     varchar(1023)   NULL  — JSON object with venue, address, lat, lon, area
```

No other custom tables — all data lives in Streams infrastructure (stream attributes, participant extras, relations).

## Stream Types

| Type | Purpose |
|---|---|
| `Calendars/calendar` | Community or personal event directory |
| `Calendars/event` | Individual event (extended by Calendars_Event) |
| `Calendars/recurring` | Recurring series category with period/days rules |
| `Calendars/availability` | Bookable time slots linked to a service |
| `Calendars/relatedParticipant` | A child, pet or other related participant a customer brings to an event. Published by the customer |
| `Calendars/reminders` | Per-user reminder notification channel |
| `Calendars/alert` | One alert of a customer: an interest, a place and a distance. Published by the customer, who is subscribed to the area streams it names |
| `Calendars/waitlist` | The people waiting for a place at a full event, in the order they joined. One per event, created when the first person joins |
| `Calendars/provider` | A provider's public page: tagline, about text, brand and the count of bookings. Named `Calendars/provider/main`, published by the provider |
| `Calendars/program` | The run of rounds of an online event: plan, timeline and state. Named `Calendars/program/<event>`, published by the event's publisher |
| `Calendars/schedule` | One person's rooms, partners and marks for an event. Published by the person, nobody else can read it |
| `Calendars/digest` | A person's choice of how to hear of new services: `frequency` of `off`, `daily` or `weekly`, and when the last summary was sent. Named `Calendars/digest`, published by the person, nobody else can read it |
| `Calendars/presence` | One person's record of when they were at an online event and how much of it. Published by the person, nobody else can read it |

## User Streams

| Stream Name | Purpose |
|---|---|
| `Calendars/participating/events` | Category tracking events user has joined |
| `Calendars/calendar/main` | Community events calendar |
| `Calendars/user/calendar` | Personal calendar |
| `Calendars/user/reminders` | Personal reminder channel |
| `Calendars/availabilities/main` | Community availabilities category |
| `Calendars/availabilities/{providerId}` | The availabilities of one provider, a `Streams/category` published by the community. Followers are its subscribed participants |

## Roles

`Calendars/admins` — Can create/edit/delete events, bypass payment, manage recurring categories. `Calendars/staff` — Can be auto-joined to availability-generated events, limited role management.

### Staff access

`Calendars/staff`, `Calendars/organizers` and `Calendars/matchmakers` are contact labels of the community, and they run events without owning them. When an event is created, `Calendars_Event::grantStaffAccess()` gives each of these labels a `Streams_Access` row on the event with admin level 30, which is "manage". The Games plugin asks for manage level before it opens a round or a tournament or mints the door code, so without the rows only the event's owner could run a game. The levels are read from `Calendars/events/staffAccess`, a map of label to admin level, and a label set to 0 is left out. A row that is already at or above the level is not touched, and nothing is lowered.

Manage level is also what the attendees panel (`Calendars/attendees`) takes for an administrator, so staff see who came, who invited them and what each person paid. The attendance sheet is not affected: it asks for write level 40 or the `screener` role. To keep staff out of the payment details, set `Calendars/staff` to 0 in `Calendars/events/staffAccess`; staff then cannot run games either.

Events made before this existed are brought up to date by `scripts/Calendars/staff-access.php`, run from the app. It can be run any number of times.

### Check-in and the Games plugin

A check-in records an arrival with the Calendars attendance record (the `attendee` or `arrived` role). `Calendars/checkin` (a signed QR code that staff scan) and `Calendars/attending` (the attendance sheet) also call `Calendars_Event::recordArrival()`, which calls `Games_Event::checkin()` when the app has the Games plugin and does nothing when it does not. One scan then leaves a Calendars attendance record and a Games arrival in `games_scan`, and Games can use the arrival for its person-to-person scans. A failure in Games is logged and does not fail the check-in. `Calendars/checkin/skipGames` set to true turns it off. Undoing an attendance mark leaves the Games arrival, which records the door and not attendance.

The other direction is the Games door code. `Games_Event::checkin()` joins the person who scans it to the event, and on a booking that would make a stranger a participant. The plugin hooks the Games event `Games/checkin/join` (`Calendars/after/Games_checkin_join`) and tells it not to join anyone who is not already a participant of the event. They get an arrival and nothing else. A customer who has booked is joined as before, which changes nothing for them.

### Games on the event page

When the app has the Games plugin, the event page has a Games card under the list of participants. It shows the round that is open, the result of one that has just closed, and earlier rounds with links to the event's Games page, and it gives the people who run the event (staff, organizers, matchmakers and the owner) the buttons to open a round: a caption battle, two truths and a lie, an icebreaker duel, interest bingo, or a tournament. It is added by `Calendars/event` when `Games/host` is defined, and an app without the plugin has no card and no error. The Games plugin needs MySQL or MariaDB, so it is not in the plugin list of the SQLite Calendars app.

### Following, alerts and the waitlist

A customer can follow a provider, ask to hear about a kind of service near a place, and wait for a place at a class that is full.

**Follow.** Each provider has a category stream `Calendars/availabilities/{providerId}`, published by the community and titled with the provider's name. `Calendars_Availability::aggregate()` relates every new and edited availability to it (`Calendars_Alerts::relateAvailability()`), and following is a subscription to that stream, so the `Streams/relatedTo` message reaches the followers' subscription rules. The provider is the publisher of the availability's service, which in the seeded app is the community itself. `Calendars_Alerts::providerCategory()` refuses the id `main`. The tool `Calendars/follow` draws the button and the count of followers, and the event page shows it for a logged-in customer.

**Alerts.** An availability that has a place is also related to the `Places/interest` streams around the place, one for each distance in `Places/nearby/meters`, named after the service title, and to the `Places/nearby` streams. A customer's alert (`Calendars_Alerts::addAlert()`) is a `Calendars/alert` stream that they publish, with the interest, the place and the distance as attributes, and a subscription to the four `Places/interest` cells around the place at that distance. An empty interest means any service. The place is the browser's position or the `Places/user/location` stream the customer saved. A customer can have `Calendars/alerts/max` alerts (20 by default), and adding the same alert twice does nothing. The tool `Calendars/alerts` lists them, removes them and adds one, and the app opens it from an Alerts button. The streams that an alert touches have their read level lowered to 25, which is below `participants`, so another customer cannot read who is subscribed where.

**Waitlist.** A customer who cannot book a full event joins its waitlist (`Calendars_Waitlist::join()`). When somebody leaves, the first people in line whose places fit are offered the free places in the order they joined, and a place that is offered is held for `Calendars/waitlist/holdSeconds` (an hour by default, or the event attribute `waitlistHoldSeconds`). Nobody else can book a held place: `Calendars_Event::going()` and the availability's list of free slots count the places held for other people. The person it is held for books in the usual way, which takes them off the list. If the hold runs out, the cron script `scripts/Calendars/waitlist.php` (`Calendars_Waitlist::sweep()`) takes them off and offers the place to the next person. With `Calendars/waitlist/skipOver` set, a person whose group does not fit is passed over, and by default the line is strict. The offer and the expiry are messages `Calendars/waitlist/offer` and `Calendars/waitlist/expired` on the customer's `Calendars/user/reminders` stream, which is created when the first one is sent and for every new user. The tool `Calendars/waitlist` draws the full, waiting and held states and the "Book it now" button.

Availabilities that existed before are brought up to date with `scripts/Calendars/alerts.php`, which can be run any number of times.

Pushing a notification to a device or an open page, and sending the email, is done by the Streams node server. The messages are posted without it, and a page that is waiting for a change loads again to see it. A follower is notified only if the category's `Streams/relatedTo` messages may be read at the level in `Streams/types/Streams/category/messages/Streams/relatedTo/notifyReadLevel`, which this plugin sets to `relations` so that the category itself can stay at read level 25.

### Telegram and the summary

A customer can connect a Telegram account, ask the bot for services and be told of new ones there. It needs the Telegram plugin, the platform listed in `Users/apps/platforms`, an entry `Users/apps/telegram/<app>` with the bot's `token` and `botUsername` and `module` set to `Calendars`, and the webhook of the Telegram plugin (`web/telegram.php`) registered with a secret token. The Telegram plugin tries the handlers of the module first, so for that app `Calendars/telegram/message/response` and `Calendars/telegram/callback_query/response` come before its own. They call `Calendars_Telegram::handleMessage()` and `handleCallback()` and pass what they do not recognize back to the Telegram plugin's own handlers, so a `/start invite-…` link and the buttons of other plugins keep working. Everything that Telegram says is in the strings `Calendars/content` under `telegram`.

**Connecting.** The tool `Calendars/alerts` (the Alerts dialog of the app) has a Connect Telegram button. It asks the endpoint `Calendars/telegram` (POST), which makes a `Users/authenticate` intent for the logged-in person and answers with `https://t.me/<bot>?start=intent-<token>`. When the person presses Start, the Telegram plugin accepts the intent, which attaches the Telegram account to the person who made it, and the bot confirms. The dialog asks again every three seconds and shows the account as connected. A link works once: the Telegram plugin ignores an intent that is complete, so the link cannot be used to attach a second chat to the account, and a person who presses an old link is treated as having sent a plain `/start`. The endpoint's GET answers with `enabled`, `linked`, `botUsername` and `url`, and DELETE disconnects. A person who writes to the bot without having connected anything gets an account of their own, which later bookings on the site do not share.

**Commands.** `/start` greets by the first name Telegram gives, `/help` lists the commands, `/mine` lists the person's next bookings, `/near` asks for a location (the reply keyboard has a button for it) and lists the in-person services within `Calendars/telegram/meters` (10 km by default) of it, at most `Calendars/telegram/limit` (5), `/book <words>` searches the directory, and a plain message is a search too. `/follow` and the buttons under each service follow or unfollow its provider, and the button under the results of `/near` makes an alert for that place. `/digest` chooses between each new service, a daily summary and a weekly one. The bot answers in private chats only. Booking and payment stay on the site: a service in the bot links to `?availability=<id>`, because credits are charged there. The list of commands is registered with Telegram by `Calendars_Telegram::registerCommands()`, which the script `scripts/CalendarsApp/telegram-commands.php` of the app calls.

**Being told.** A person who connected Telegram is told of new services there because the app puts `telegram` first in `Streams/rules/deliver/default`, and the Streams node server tries the destinations of a rule in order and stops at the first that works. If Telegram refuses the message (the person blocked the bot) the next destination, the email, gets it. Telegram is reached with the plugin's `Telegram_Bot` in PHP and in node, both of which read `Telegram/bot/apiUrl` (the real API by default) so that a test can point them at a mock.

**Summaries.** Some people want one message a day or a week. `Calendars_Digest::set($userId, $frequency)` keeps the choice in the private stream `Calendars/digest` and moves the delivery rule of the person's follows and alerts (`Calendars_Alerts::followed()` lists the follows) to `Streams/rules/deliver/digest`, which is configured as an empty list. The node server then delivers nowhere and keeps the message in the stream, so nothing is lost and nothing is sent. New follows and alerts get the rule as they are made (`Calendars_Digest::ruleFor()`). `Calendars_Digest::run()`, which the cron script `scripts/CalendarsApp/digest.php` calls every hour, finds the people whose period has passed and sends each the services that appeared since the last summary: in the categories of the providers they follow, and near the places of their alerts, which are searches with the option `since` of `Calendars_Directory::search()`. Their own services are left out, each service is listed once, and a summary shows `Calendars/digest/max` (8) and says how many more there are. It goes to Telegram if the person connected it and falls back to the email (view `Calendars/email/digest`, strings `Calendars/content` under `digest`). The period starts again when the summary was sent or when nothing was new, and stays where it was if neither Telegram nor the email could be reached, so the next run tries again. Choosing each new service again puts the rules back.

### Provider pages and the directory

A provider is the publisher of a service: a person or a community. Each has a page at `Calendars/provider/{providerId}` with a logo, a cover picture, colors, a font, a tagline, an about text, the provider's services, an average rating, the latest reviews and a Follow button. The page is the stream `Calendars/provider/main`, which `Calendars_Provider::ensure()` creates the first time an availability of the provider is listed, and relates to the community's category `Calendars/providers/main`. Its read level is `content`, nobody can write to it, and `Calendars_Provider::update()` changes it for the provider, or for an administrator of the community when the provider is the community.

The brand is kept as data: `accent`, `ink`, `background`, `font` (a key of `Calendars/providers/fonts`), `site`, `logo` and `cover`. `Calendars_Provider::style()` makes custom properties from it (`--accent`, `--accent-soft`, `--on-accent`, `--ink`, `--muted`, `--surface`, `--font`), and the page sets them on its own wrapper element, so they reach the page and nothing outside it. The follow button and the cards of the directory read the same properties, with the app's colors as their fallback. A color must be `#rgb`, `#rrggbb`, `rgb()` or `rgba()` and is stored as `#rrggbb`. The pictures are sent as data URIs and saved by `Q_Image::save` under `Q/uploads/Calendars/provider/{providerId}/`. The tool `Calendars/provider/edit` is the form: it previews colors as they change, cuts a picture to 400 or 1600 pixels in the browser before it is sent, and can fill colors and font from a website address (`Calendars_Provider::suggestBrand()`), which needs the Websites plugin and a browser on the server.

The directory (`Calendars_Directory::search()`, the tool `Calendars/directory`, the page `Calendars/find`) searches on the server. It takes words (every word must be in the title, description, provider name or tagline), an interest or the category in front of a colon in an interest title, a place and distance, a lowest rating, a price range, free only, in demand, and a view: the services themselves, or one entry for each provider. It sorts by bookings, rating, price, distance or newest, and pages. A search reads the availabilities that are related to the community's category (or to one provider's), up to `Calendars/directory/candidatesMax`, takes the distance from each one's `location` attribute, and does the filtering and sorting in PHP after one query each for the provider pages, the users and the ratings.

A booking counts as demand when a customer joins an event (`Calendars/after/Calendars_event_going`). The count is kept in the attribute `demand` of the availability and of the provider's page as a number for each day, and the last `Calendars/directory/demandDays` days are added up. A service or provider is "in demand" at `Calendars/directory/inDemandMin` bookings. Rating comes from `Users_Total` for the vote types in `Calendars/ratings`, and the provider's reviews are the streams related to its page with the relation in `Calendars/providers/reviewRelation`; both are off until the app that collects the votes names them.

### Online and hybrid events

An availability, and the events made from it, are held **in person**, **online**, or **both** (hybrid). The attribute `mode` holds `inPerson`, `online` or `hybrid`. `Calendars_Availability::aggregate()` takes it as the option `mode`: `online` keeps no place and needs the online part, `inPerson` keeps no online part and needs a place, and `hybrid` needs both. An availability saved before there was a mode has the one its fields give (`Calendars_Online::modeOf()`): a place and an online part make it hybrid. The online part is `teleconference` (true) and, for a meeting held somewhere else (Zoom, say), `teleconferenceUrl`. An event made from it gets `mode` and a `teleconference` attribute that is the link, or "online" when the room is made here.

How a person attends is chosen when they book. The participant's extra `attend` is `inPerson` or `online`. An event held one way is attended that way, and an event held both ways takes the field `attend` of `Calendars/event` (in person unless said otherwise). `Calendars_Online::chooseAttend()` refuses a value the event does not offer with `Q_Exception_WrongValue`. A recurring booking keeps the choice. A booking cannot change it afterwards: cancel and book again. The attendance sheet marks the people who attend online, so nobody looks for them at the door, and a person who attends online skips the QR check-in because joining online marks them as arrived.

An app can price the two differently. The payment check passes the choice to `Assets_Credits::pricingAdjustment()` as `attend` in the context, which the Calendars app uses for a rule of kind `mode`.

**Joining.** The tool `Calendars/join` and the endpoint `Calendars/join` (GET for where the person stands, POST to join) show a "Join online" button. `Calendars_Online::status()` says whether the person may join now and, when not, why: not online, not going, booked in person, not paid yet (a `payment.type` of `required` and a participant `paid` that is not `fully`), cancelled, waiting for enough people (a deal that is still proposed), too early, ended. People who booked can join `Calendars/online/joinOpensMinutes` (10) before the start. The provider, the staff and an administrator can join `hostOpensMinutes` (30) before it, and the room opens when the first of them joins, so the host owns it. The window closes at the end plus `keepOpenMinutes` (0).

What joining does depends on the event. With a link in `teleconferenceUrl` the answer is `{kind: "url", url}` and the browser opens it in a new tab, and no room is made. Otherwise the answer is `{kind: "room", publisherId, streamName}` of a Media WebRTC room related to the event as `Calendars/event/webrtc`, created lazily by the first host who joins (`Calendars_Online::ensureRoom()`, which needs the Media plugin and its packages), and the person gets an access row on it (`Calendars_Online::admit()`), after which the tool starts `Q.Media.WebRTC.start`. Joining marks a person who booked as an attendee, sets the participant extra `joinedOnline`, and does not mark a host. The link of a meeting held elsewhere is stored in an event attribute that anyone who can read the event can read, so it is not a secret. An event made before there was a mode keeps the Media plugin's own button.

Not built: recording the session to the AI plugin for a transcript and notes.

### Rounds: breakout rooms, speed dating and roaming

The shared plan of an event is its program, and what one person is to do in it is that person's schedule.

An online event can be split into small rooms that people are moved between on a clock. The host starts a run from the tool `Calendars/program` on the event page, and `Calendars_Program` does the work. A run has a **plan**: the preset it began from (`breakout`, `interest`, `speedDating` or `roaming`, the plans in config `Calendars/program/presets`), how people are grouped (`size`, `interest`, `pairs` or `manual`), the group size, the number of rounds, the seconds of a round, a countdown, a gap between rounds, and a mode. Any key of a preset can be overridden in the request.

The mode says what happens when a round starts. `forced` switches the person's conference to their room when the countdown ends. `invite` shows the countdown and a button, and moves the person when they press it. `roaming` makes tables and no groups: the hosts walk between them and nobody is moved. The countdown is the one the Media plugin already shows for a speaker's turn, and the move is `conference.switchTo()`, which a livestream follows, so a host who is streaming brings the camera to each table they visit.

Grouping by `pairs` with `rounds` of 0 gives every person a round with every other person, by the circle method, so nobody meets twice. Grouping by `interest` uses the interests the people have in common. `manual` is arranged by the host with `move`. Each round a table has a Media WebRTC room of its own, made once and reused by position (a table keeps its number from round to round), related to the event with the relation `Calendars/program/table`. The rooms are not events: a speed date has no page, no price and no calendar entry. A breakout that belongs in a conference programme is an event of its own, and a one-to-one meeting is an event with two participants.

The run is kept in the stream `Calendars/program/<event>`, published by the event's publisher: the plan in its attributes, the timeline in its content, and each action as a message (`Calendars/program/started`, `retimed`, `planned`, `ended`), so a page that opens late reads the state and one that is open follows it. Each person's assignment is kept in a private stream `Calendars/schedule/<event>` that the person publishes and nobody else can read: the table and the partners of each round, and the person's yes or no for each partner. The server reads it and a person's page gets only their own. In a run of pairs, a yes from both people makes a match. Matches are related to the person with the contact label `Calendars/matches`, and the tool shows a match to the person at once.

The host can add a minute, end the round now, group the rounds still to come again (after people arrive late), move one person, and end the run. A round that ends early or is extended moves every later round. A run whose last round is over lets a new one start. Limits: 30 rounds and 400 people (config), a schedule of 4095 characters, a program of 1023 characters of attributes.

The endpoint `Calendars/program` (GET slot `program`, POST with `action` of `start`, `end`, `extend`, `replan`, `move`, `mark` or `matches`) is what the tool calls. Real WebRTC was not exercised here: the tests stand in for the conference object and check what the tool decides and when.

### Presence: the signed record of who was there

`Calendars_Presence` keeps, for each person and each online event, when they came, when they left and how much of the event they were in. It is a private stream `Calendars/presence/<event>` that the person publishes, with the join and leave intervals, the seconds of camera measurement, and a series by the minute. The page in the room sends the server a heartbeat every 15 seconds (`Calendars/presence`, POST `beat`), which extends the open interval to the time the beat arrived by the server's clock. A silence of more than 45 seconds closes the interval at the last beat and the next beat starts another. What the page says it measured is capped at the time that went by since the last beat, so a page cannot claim more time than passed.

The record becomes a **receipt**: the intervals and totals, the event and the person, and the time it was issued, signed with `Q_Utils::signature`, which is an HMAC with the server's own secret (config `Q/internal/secret`, or the one the server makes for itself under `APP_LOCAL_DIR/Q/entropy`). `Calendars_Presence::verify()` checks one. Only this server can make or check a receipt. It shows what the server saw. It does not show that the page told the truth about the face and the eyes, because a changed page can send any numbers. A receipt that has to hold against the person it is about would need the room's media server to attest to the connection times, which is not built.

An event can ask for more. The event attribute `presence` holds `track`, a list of `face`, `attention` and `match`, and `hostSees`. When it asks, the page shows a card before the camera is used, and what it tells the person is that the video is never sent or recorded: the camera is read on the device and only numbers leave it.

- **face** is 1 while a face is in front of the camera (`Users.Faces`, BlazeFace). The time with a face and the longest time in a row are measured with the eye tracking off.
- **attention** is 1 while the tab is visible and has the focus, a face is in view, and, when the eyes are followed (`Users.Eyes`, WebGazer, calibrated by `Calendars.Presence.calibrate()`), the gaze is on the target rectangle or near it.
- **match** runs from 0 to 1, where 0.5 is the distance under which the face is taken to be the one enrolled (config `Calendars/presence/matchThreshold`). The face template is the 128 numbers the AI plugin computes when a profile picture is uploaded (see the AI README: `AI_Face`), kept in a stream only the person can read. The page downloads it and compares on the device.

Once a second the page sends three numbers over the room's data channel as a `presence` message, `{f, a, m}`, to the people who run the event and to nobody else: the server names them in `settings.viewers` (the event's publisher and its staff), the page sends only on channels that are open, and the Media plugin lets the message type through. The host's tool shows them live. A site administrator runs every event and sees the records of the server, not the live numbers.

What the hosts see is set by the attribute `presence.hostSees`, or else by config `Calendars/presence/hostSees`: `both` (the default) lists each person and the totals, `each` lists the people only, and `aggregate` shows the totals only and sends no live numbers at all. A person who came sees only their own figures and receipt. `Calendars_Presence::vtt()` makes a WebVTT file of timed metadata, a cue for each minute with the share of face, attention and match, to go with a recording.

An event whose meeting is held elsewhere, at a link, records the time the person pressed the button and nothing after it.

### Deals: events that run only if enough people book

An availability, or a service, can ask for a minimum of people and a time to decide. The minimum is `peopleMin`, and the attribute `deal` holds `{"hours": 24, "confirmAt": "minimum"}`, which reads "decide 24 hours before the start". `hours` is a whole number from 1 to `Calendars/deals/hoursMax` (720) and a deal needs a `peopleMin` of two or more. An event made from the availability copies the setting, so editing the availability later does not change events that exist, and it starts as `proposed` (the attribute `dealState`). The editor's last step has the controls: "Run only if enough people book", the minimum, the hours and when to confirm.

People pay when they book, as for any event, so a deal that fails is a refund and not the release of a hold. While an event is proposed, a customer who cancels gets everything back whatever the cancellation schedule says, because the event may not run. Once it is confirmed the schedule applies as it does for any event.

An event is **confirmed** when it has the minimum (`confirmAt: minimum`, the default) or, with `confirmAt: deadline`, at the decision time if it has the minimum by then, which lets people who booked cancel for nothing until the decision. It **fails** at the decision time with fewer than the minimum. A failed event is closed, which refunds everyone in full through the path of a cancelled event, and closing removes its relation to the availability. Related participants take places, so they count toward the minimum.

After the decision time a slot cannot be booked: `Calendars/availability/response/data` leaves it out and the booking is refused with `Calendars_Exception_DealClosed`. A reservation quote (`$params['quote']`) describes the deal in `dealNotes` and does not refuse. A booking, and a request to the `Calendars/deal` endpoint, decide an event whose time has passed. `scripts/Calendars/deals.php` does the same for the events that nobody books or opens, and it is run from cron every few minutes. It prints how many events it checked, confirmed, failed and refunded, and how many are still waiting. Its `closed` count is the failed events that an earlier run did not finish closing.

An event that has started under its minimum with nobody having decided is not failed, because leaving an event refunds nothing once it has started. The script counts it as `late` and logs it, and the provider decides.

When `Calendars/deals/nudgeWhenMissing` places or fewer are missing, the people who booked and the provider's followers are told once for each number of missing places (`Calendars/deal/near`). The followers' message goes to the provider's category, so it needs the node server to reach them. Confirming and failing are posted on the event as a `Calendars/deal` message with the state, and to each person's `Calendars/user/reminders` stream as `Calendars/deal/confirmed` and `Calendars/deal/failed`, once each.

The tool `Calendars/deal` shows an event's progress, a bar of booked against the minimum, when it is decided, and that it is on or was cancelled and refunded. It draws nothing for an event that is not a deal and follows the event's messages. The endpoint `Calendars/deal` (GET slot `deal`, fields `publisherId` and `eventId`) answers with the same status.

## Configuration

```json
{
    "Calendars": {
        "alerts": { "max": 20 },
        "waitlist": { "holdSeconds": 3600, "skipOver": false },
        "telegram": { "meters": 10000, "limit": 5 },
        "digest": { "max": 8 },
        "program": { "maxRounds": 30, "maxPeople": 400, "tableTitle": "Table {n}" },
        "providers": { "taglineMax": 140, "aboutMax": 4000, "imageMaxBytes": 4000000, "servicesLimit": 24, "reviewRelation": null, "reviewsLimit": 5 },
        "directory": { "limit": 12, "limitMax": 50, "candidatesMax": 2000, "inDemandMin": 3, "demandDays": 30 },
        "ratings": { "service": null, "provider": null },
        "deals": { "hoursMax": 720, "confirmAt": "minimum", "nudgeWhenMissing": 2 },
        "online": { "joinOpensMinutes": 10, "hostOpensMinutes": 30, "keepOpenMinutes": 0 },
        "events": {
            "defaults": {
                "duration": 7200,
                "peopleMin": 0,
                "peopleMax": 100,
                "payment": { "amountMin": 1, "amountMax": 1000, "currency": "credits" }
            },
            "admins": ["Calendars/admins", "Users/owners", "Users/admins"],
            "staffAccess": { "Calendars/staff": 30, "Calendars/organizers": 30, "Calendars/matchmakers": 30 }
        },
        "checkin": { "skipGames": false },
        "cancellation": {
            "schedule": [
                { "hoursBefore": 48, "percent": 100 },
                { "hoursBefore": 24, "percent": 50 }
            ]
        },
        "event": {
            "reminders": { "86400": {"selected": true}, "3600": {"selected": true}, "600": {} },
            "templateStyle": "classic",
            "hideLocationIfNotPaid": true
        }
    }
}
```

`Calendars.cancellation.schedule` is optional and absent by default. An event or a service can carry its own `cancellationSchedule` attribute, which wins over the config.

Related participants need an entry in the Assets config, which the Calendars plugin reads to find the relation type:

```json
{
    "Assets": {
        "service": {
            "relatedParticipants": {
                "Calendars/relatedParticipant": { "streamName": "Calendars/relatedParticipants", "relationType": "Calendars/relatedParticipant" }
            }
        }
    },
    "Calendars": {
        "relatedParticipants": {
            "dropOff": false,
            "labels": {
                "child": { "singular": "Kid", "plural": "Kids" },
                "pet": { "singular": "Pet", "plural": "Pets" },
                "other": { "singular": "Guest", "plural": "Guests" }
            }
        }
    }
}
```
