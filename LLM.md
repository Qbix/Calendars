# Calendars Plugin — LLM Coding Primer

Supplement to the Q Framework, Streams, Places, and Assets primers. Covers events,
going states, recurring schedules, availabilities, reminders, and calendar export.

---

## 1. Creating Events

```php
// Full event creation with location, payment, recurring
$event = Calendars_Event::create(array(
    'eventTitle'         => 'Weekly Meetup',
    'interestTitle'      => 'Hiking',           // or array of titles
    'placeId'            => $googlePlaceId,      // Google Places ID
    'localStartDateTime' => '2024-03-15 18:00',  // local to venue timezone
    'localEndDateTime'   => '2024-03-15 20:00',  // optional
    'duration'           => '2:00',              // alternative to endTime (H:M)
    'startTime'          => null,                // unix timestamp overrides localStartDateTime
    'endTime'            => null,                // unix timestamp overrides localEndDateTime
    'publisherId'        => $communityId,        // defaults to logged-in user
    'communityId'        => $communityId,        // for relating to community calendar
    'experienceId'       => 'main',              // or array of IDs
    'description'        => 'Meet at the trailhead',
    'icon'               => $imageUrlOrData,     // auto-searched if omitted
    'teleconference'     => false,               // true = create WebRTC room
    'peopleMin'          => 2,
    'peopleMax'          => 20,
    'labels'             => "Users/members\tUsers/guests",  // tab-delimited access labels
    'payment'            => array(               // null = free event
        'type'     => 'required',                // 'required' or 'optional'
        'amount'   => 10,
        'currency' => 'USD'
    ),
    'recurring'          => array(               // null = one-time event
        'period' => 'weekly',
        'days'   => array('Mon' => array(), 'Wed' => array())
    ),
    'contact'            => 'organizer@example.com'
), $skipAccess);
// Returns Streams_Stream (the event)
// Auto-relates to: community calendar, location, interests, nearby grid

// Event stream attributes after creation:
// startTime, endTime, timezoneName, venue, communityId, peopleMin, peopleMax,
// labels, labelTitles, payment, teleconference, eventUrl, ticketsUrl, userId
```

---

## 2. Going States (RSVP)

```php
// Set a user's going state
$participant = Calendars_Event::going($eventStream, $userId, 'yes', array(
    'skipPayment'            => false,   // true = bypass payment check
    'paid'                   => false,   // set if already paid externally
    'autoCharge'             => false,   // true = auto-charge saved card
    'skipRecurringParticipant'=> false,  // true = don't update recurring prefs
    'skipSubscription'       => false,   // true = join without subscribing
    'relatedParticipants'    => null     // array of related streams (pets, etc.)
));
// Throws Q_Exception if event already started
// Throws Streams_Exception_Full if peopleMax reached
// Returns Streams_Participant with extra.going = 'yes'|'maybe'|'no'

// Check going state
$going = Calendars_Event::getGoing($eventStream, $userId);
// Returns 'yes', 'no', or 'maybe'

// With participant object
$result = Calendars_Event::getGoing($eventStream, $userId, true);
// Returns ['participant' => Streams_Participant|null, 'going' => 'yes'|'no'|'maybe']

// Payment flow when going='yes' on a paid event:
// 1. Assets::pay() is called
// 2. If credits sufficient → going='yes', role='registered'
// 3. If credits insufficient → going='maybe', role='requested',
//    paymentIntent returned for client-side payment prompt
// 4. After payment webhook → going upgraded to 'yes' via
//    Calendars/after/Assets_credits_spend hook
```

**Participant roles (grouped — granting one revokes siblings):**
```
Group 1: rejected, requested, registered
Group 2: attendee, arrived
```

---

## 3. Querying Events

```php
// Events the user is participating in
$streams = Calendars_Event::participating(
    $userId,                    // null = logged-in user
    strtotime('-1 hour'),       // fromTime (earliest endTime)
    strtotime('+30 days'),      // untilTime (latest startTime)
    array('yes', 'maybe')       // going filter — string or array
);
// Returns array of Streams_Stream objects

// Also available on the Calendars class (same signature)
$streams = Calendars::participating($userId, $fromTime, $untilTime, $going);

// Get community calendar stream
$calendar = Calendars::stream($communityId, 'main');
// Returns Calendars/calendar/main stream (creates if missing)

// Get event info for iCal export
$info = Calendars_Event::info($eventStream, 'America/New_York');
// Returns: publisherId, streamName, startTime, endTime, start, end,
//          timezoneName, title, content, url, address, createdTime

// Check admin permissions
$isAdmin = Calendars_Event::isAdmin($userId, $communityId);
// Checks roles: Calendars/admins, Users/owners, Users/admins
```

---

## 4. Recurring Events

```php
// Make an event recurring
$recurringCategory = Calendars_Recurring::makeRecurring($eventStream, array(
    'period' => 'weekly',
    'days'   => array(
        'Mon' => array(),                       // all day
        'Wed' => array(array('9:00', '10:00')), // specific time slots
        'Fri' => array()
    )
));
// Creates Calendars/recurring stream with period + days attributes
// Relates event to recurring category via 'Calendars/recurring' type

// Get recurring category from an event
$recurringStream = Calendars_Recurring::fromStream($eventStream);
// Returns Streams_Stream or null

// Get last event in a recurring series
$lastEvent = Calendars_Recurring::getLastStream($recurringStream);

// Calculate next occurrence time
$nextTime = Calendars_Recurring::calculateTime($currentStartTime, array(
    'period' => 'weekly',
    'days'   => array('Mon' => array(), 'Thu' => array())
));
// Returns unix timestamp of next valid day

// Set per-user recurring preferences
$participant = Calendars_Recurring::setRecurringParticipant($eventStream, array(
    'period' => 'weekly',
    'days'   => array('Mon' => array(array('9:00','10:00'))),
    'startDate' => '2024-03-01',
    'endDate'   => '2024-06-01',
    'relatedParticipants' => array(
        array('publisherId' => $pid, 'streamName' => $sn)
    ),
    'updateExistingStreams' => true,  // apply to future events
    'skipStream'           => false  // skip current event
));
// Stored in Streams_Participant.extra on the Calendars/recurring stream
```

---

## 5. Availabilities (Service Booking)

```php
// Create or update an availability
$availability = Calendars_Availability::aggregate(array(
    'template'  => array(                       // REQUIRED: Assets/service stream
        'publisherId' => $publisherId,
        'streamName'  => 'Assets/service/Q123'
    ),
    'location'  => array(                       // REQUIRED (or teleconference)
        'placeId' => $googlePlaceId,
        'area'    => array('publisherId' => $pid, 'streamName' => $areaName)
    ),
    'timeSlots' => array(                       // REQUIRED
        'Mon' => array(array('9:00', '10:00'), array('14:00', '15:00')),
        'Wed' => array(array('10:00', '11:00')),
        'Fri' => array(array('9:00', '10:00'))
    ),
    'teleconference'     => false,
    'recurringStartDate' => '2024-03-01',
    'recurringEndDate'   => '2024-06-01',
    'peopleMin'          => 1,
    'peopleMax'          => 5,
    'labels'             => array('Users/members' => 'Members')
));
// Returns Calendars/availability stream
// Auto-creates recurring category and relates to Assets/service + location

// Generate events from an availability
$events = Calendars_Availability::createEvents($availabilityStream, array(
    'recurring'    => true,       // participate user during creation
    'paymentCheck' => false,      // true = just check cost, don't create
    'userId'       => $userId
));
// Returns array of Calendars/event streams (or cost check results)

// Chain: Assets/service → Calendars/availability → Calendars/event
// The service template provides: title, content, icon, price, currency, payment type
// The availability provides: timeSlots, location, capacity, recurring rules
// Events are the bookable instances created from the availability
```

---

## 6. Payment

```php
// Set payment info on an event
Calendars_Payment::setInfo($eventStream, array(
    'type'     => 'required',    // 'required', 'optional', or 'free'
    'amount'   => 25,
    'currency' => 'USD'
));
// Validates against Calendars.events.defaults.payment.amountMin/amountMax
// Saves to stream attribute 'payment'

// Payment is enforced in Calendars_Event::going() when type='required'
// Publishers and admins bypass payment automatically
```

### Related participants (kids, pets, anyone registered who has no account)

```php
// A related participant is a stream the customer publishes, related to the event with relation type Calendars/relatedParticipant.
// Off until the site adds an Assets.service.relatedParticipants["Calendars/relatedParticipant"] entry (see section 13).
$saved = Calendars_RelatedParticipants::forUser($userId);            // [{publisherId, streamName, title, kind}, ...]
Calendars_RelatedParticipants::add($userId, 'Mia', 'child');          // kind: a key of the labels that apply; child | pet | other by default
Calendars_RelatedParticipants::add($userId, 'Zed', 'pioneer', array('pioneer'));  // 4th argument: the kinds allowed here
Calendars_RelatedParticipants::remove($userId, $streamName);          // refused while booked on an event that has not started

// Book with related participants: each takes a seat, is charged seat price x the priceFactor of its kind, and counts against peopleMax
Calendars_Event::going($event, $userId, 'yes', array(
    'relatedParticipants' => array(
        array('publisherId' => $userId, 'streamName' => 'Calendars/relatedParticipant/Qabc'),
    )
));
// Calling going('yes') again with a longer list on a booking that is already paid is the same as
// Calendars_Event::addRelatedParticipants($event, $userId, $list): it relates the ones not yet on the event and charges only
// those seats. Leaving one out removes nothing. Taking a related participant off a paid booking is not supported, because
// the charge for the place would stay with the host. Cancel and book again instead.

Calendars_Event::relatedParticipantsOf($userId, $event);   // the user's related participants on the event
Calendars_Event::seatsTaken($event);              // participants plus their related participants
Calendars_Event::paidRelatedParticipants($event, $userId); // stream names already paid for (participant extra "paidRelatedParticipants")
```

- `Calendars_Event::relateParticipants($userId, $event, $list)` makes the user's related participants on the event exactly `$list`: it relates the listed ones and unrelates the others. Call it once with the full list, existing and new. `addRelatedParticipants()` does that for you.
- Relating a related participant to an event the user already participates in is charged by the `Calendars/after/Streams_relateTo_Calendars_event` hook. `Calendars_Event::$chargedTogether` and the participant extra `paidRelatedParticipants` keep that hook from charging a seat a second time when `going()` already paid for it.
- If the payment for the added seats fails, `going()` unrelates the ones it just related and rethrows. A `success => false` result with no exception leaves the user at `maybe` with the related participants related, which is the pending-payment state.
- An availability offers related participants when its `relatedParticipants` attribute is true or it has `relatedParticipantLabels` of its own. `Calendars_Availability::createEvents` prices the customer's seat (none on a drop-off) plus `seatFactor` seats for the related participants they register.
- Labels: what people read is a label set, a map from kind to `{singular, plural, icon, priceFactor, max}`, in the attribute `relatedParticipantLabels` of a service, availability or event.
  ```php
  Calendars_RelatedParticipants::labels($stream);          // the set that applies: event, availability, service, config Calendars/relatedParticipants/labels, built-in. Never empty
  Calendars_RelatedParticipants::explicitLabels($stream);  // only what is stored on this stream
  Calendars_RelatedParticipants::normalizeLabels($input);  // clean a set from a form: key [a-z][a-z0-9_]{0,23}, names 30 characters, priceFactor 1|0.5|0, max 1..20|null, 8 kinds
  Calendars_RelatedParticipants::copyDown($from, $to);     // $to gets the set that applies to $from unless it has its own; the caller saves $to
  ```
  The first non-empty set wins whole. `priceFactor` and `max` are enforced: a related participant costs `round(seat price x priceFactor, 2)`, a factor of 0 is not charged and not refunded, a kind that is not in the set counts as 1.0, and `checkLimits` throws `Q_Exception_WrongValue` for a kind the set does not offer or a count above `max`, both on booking and on a later addition.
  ```php
  Calendars_RelatedParticipants::seatFactor($event, $userId, $names);   // seats the named related participants take: 1 each, 0.5 or 0 by kind
  Calendars_RelatedParticipants::checkLimits($event, $userId, $names, $new = null);
  Calendars_RelatedParticipants::applySettings($stream, $labels, $dropOff = null);  // normalize and store both attributes; an empty set clears both
  ```
  Do not put the labels under `Assets/service/relatedParticipants`: that config is read as a map of stream types.
- Client: the `Calendars/relatedParticipants` tool (`getSelected()`, `onChange`; options `publisherId` and `streamName` of the stream whose labels to use, `showHeading`, `streamType`, `selected`, `locked`) in the reservation sheet and in the event page dialog. The event tool reads the labels once (`tool.relatedParticipantKinds`) and words its row and dialog from them (`relatedParticipantWords()`). Endpoint `Calendars/relatedParticipants` (GET slots `relatedParticipants` and `relatedParticipantLabels`, POST `name`+`kind` or `remove`).
- Drop-off: the attribute `dropOff` of a service, availability or event means the customer leaves the related participants and takes no place or charge of their own. The nearest stream that has the attribute wins, even when it is false; otherwise the config `Calendars/relatedParticipants/dropOff` (default false).
  ```php
  Calendars_RelatedParticipants::dropOff($stream);   // bool for the stream's context
  Calendars_Event::fullyPaid($event, $userId);       // use this, not getPaymentsInfo()['conclusion']['fullyPaid'], which compares with one full seat
  ```
  `going()` throws `Q_Exception_RequiredField` (field `related participants`) when a customer other than the publisher or an admin books a drop-off with none registered. `seatsTaken()` counts no places for the customers of a drop-off event. The endpoint has the slot `relatedParticipantDropOff`.
- Editor: the tool `Calendars/relatedParticipantLabels` (options `labels`, `dropOff`, `inherited`, `inheritedFrom`, `onChange`; methods `value()`, `fields()`, `inheritFrom(stream, from)`) edits a set and the drop-off switch. It saves nothing: a form sends `fields()` (`relatedParticipantLabels` as JSON, always, and `dropOff`) to `Calendars/availability` (via `Calendars_Availability::aggregate`) or `Calendars_Event::create`, or writes the attributes of a service with `applySettings`. It is in the Assets service dialog, the availability composer and the event composer.
- Host view: the attendance sheet (`Calendars/attendance`, admins and screeners only) shows each customer's related participants grouped by kind.
  ```php
  Calendars_Attendance::people($event, $asUserId);        // each person has 'relatedParticipants' => grouped(), in the order of the labels
  Calendars_Attendance::relatedTotals($groups);           // [{kind, singular, plural, icon, count}] for the people who are going
  Calendars_RelatedParticipants::grouped($userId, $names, $labels);  // [{kind, singular, plural, icon, people: [{name, streamName}]}], names alphabetical
  ```
  The `attendance` slot adds `relatedTotals` and `dropOff`. The tool draws a line for each kind under the person, a totals line above the groups, and matches the search box against the names of the related participants too. Checking in a customer does not check in their related participants.
- After related participants are added, `Calendars/event/relatedParticipants` fires with `event`, `userId` and `added`.

### Games on the event page

`state.show.games` in `Calendars/event` is true when `Q.Tool.defined('Games/host')`, and the template then places `Games/host` in `.Calendars_event_games` with the event's `publisherId` and `streamName`. Without the Games plugin the flag is false and nothing is drawn. The card draws nothing for a visitor when there is no round to see, and gives an organizer the controls for opening one. `.Calendars_event_games` has no styling of its own: the card sits in the page's column, and the Games plugin's `host.css` styles what is inside it.

### Staff access and the Games plugin

```php
Calendars_Event::grantStaffAccess($event);            // access rows for Calendars/events/staffAccess (label => admin level), returns how many it added or raised
Calendars_Event::recordArrival($event, $userId);      // Games_Event::checkin() if the app has Games; true on a first arrival, null when there is no Games
```
- `Streams/create/Calendars/event` calls `grantStaffAccess()`, so staff, organizers and matchmakers hold manage (30) on every event from the start. That is what the Games handlers check with `testAdminLevel('manage')`. It also makes them administrators in the `Calendars/attendees` panel, which shows all payments. Set a label to 0 in `Calendars.events.staffAccess` to leave it out. For events that already exist run `scripts/Calendars/staff-access.php` from the app.
- `Calendars/checkin` and `Calendars_Attendance::setAttending()` (the sheet's check-in, not undoing it) call `recordArrival()`. It never throws. `Calendars.checkin.skipGames` true turns it off.
- `Games_Event::checkin()` fires `Games/checkin/join` before it joins the scanner. `Calendars/after/Games_checkin_join` sets its `$result` to false for anyone who is not a participating participant of a `Calendars/event`, so a scan of the Games door code does not book a stranger. Any other host stream type is left alone.
- To raise an existing access row use a query on `publisherId`, `streamName` and `ofContactLabel`, as `grantStaffAccess()` does. `save()` and `remove()` key on the role column as well, and SQLite stores a missing role as NULL, which no key matches.

### Cancellation fee schedule

```php
// Off by default. Event attribute "cancellationSchedule", then the service's, then Calendars.cancellation.schedule
// [{"hoursBefore": 48, "percent": 100}, {"hoursBefore": 24, "percent": 50}]
Calendars_Event::cancellationSchedule($event);          // tiers, largest hoursBefore first, or null
Calendars_Event::refundPercent($event);                 // 0 to 100. 100 with no schedule, or while $fullRefund is set
Calendars_Event::refundAmount($event, $netPaid);
Calendars_Event::cancellationPreview($event, $userId);  // paid, refund, fee, percent, scheduled

Calendars_Event::$fullRefund = true;   // the host closing an event sets this around the going('no') calls
```

- `$netPaid` is `conclusion['amount'] - conclusion['refunded']` from `Assets_Credits::getPaymentsInfo()`.
- After the event has started nothing is refunded, schedule or not.
- A refund of 0 is still recorded, because a cancellation row is what makes a later booking pay again.
- Only a refund with reason `LeftPaidStream` removes the participant (`Calendars/after/Assets_credits_refund`). Group discounts and review refunds leave them on the event.
- Endpoint `Calendars/cancellation/preview` (slot `preview`) feeds the "Cancel anyway / Keep my booking" confirm in the event tool.

### Follow, alerts and the waitlist

```php
Calendars_Alerts::providerCategory($providerId, $communityId = null, $create = false); // the Calendars/availabilities/{providerId} category, or null
Calendars_Alerts::relateAvailability($availability, $service = null);  // provider category, Places/interest and Places/nearby streams; returns array('provider' => bool, 'area' => bool)
Calendars_Alerts::follow($userId, $providerId);   unfollow(...);   following(...);   followerCount($providerId);
Calendars_Alerts::followStatus($userId, $providerId);   // providerId, name, following, self, followers
Calendars_Alerts::addAlert($userId, array('interest' => 'Morning yoga class', 'latitude' => 40.69, 'longitude' => -73.99, 'meters' => 5000));
Calendars_Alerts::alerts($userId);  removeAlert($userId, $streamName);   // alertsSlot($userId) is what the endpoint returns, with the distances on offer

Calendars_Waitlist::join($event, $userId, $seats = 1);   leave($event, $userId);
Calendars_Waitlist::status($event, $userId);   // full, free, size, onList, position, seats, holdUntil, holdSeconds
Calendars_Waitlist::offer($event);             // offers the free places to the people in line, and expires holds that ran out
Calendars_Waitlist::seatsHeld($event, $exceptUserId = null);   // places held for people who have not booked yet
Calendars_Waitlist::sweep();                   // every event with a waitlist; scripts/Calendars/waitlist.php runs it
```

- Endpoints: `Calendars/follow` (POST, DELETE, GET slot `following`; `providerId`, or the `publisherId` and `streamName` of an availability or event), `Calendars/alert` (POST with `interest`, `latitude`, `longitude`, `meters`, or none of the last three to use the saved `Places/user/location`; DELETE with `streamName`; GET slot `alerts`) and `Calendars/waitlist` (POST with `publisherId`, `eventId`, `seats`; DELETE; GET slot `waitlist`). The three handlers of the waitlist share `Calendars_Waitlist::eventFromRequest()`. Do not define a function in one handler file and call it from another, since only the file for the request is loaded.
- Tools: `Calendars/follow` (`publisherId`, `streamName`), `Calendars/alerts` (`interest`, `meters`, `omitTitle`) and `Calendars/waitlist` (`publisherId`, `streamName`, `onBook`). `Calendars/event` shows the follow button for a logged-in customer and the waitlist block for a customer who is not an administrator, and `onBook` of the waitlist calls `going('yes')`.
- The category of an alert is the interest title normalized (`Places_Interest::streams` names the stream `Places/interest/main/{geohash}/{meters}/{interest}`). The experience id stays `main`.
- A held place counts in the capacity check of `going()` and `addRelatedParticipants()` and in `Calendars/availability/response/data`, for everyone except the person it is held for. `Calendars/after/Calendars_event_going` calls `Calendars_Waitlist::claimed()` and `Calendars/after/Calendars_event_leave` calls `offer()`.
- Creating a stream with a null publisher needs a logged-in user even with `skipAccess`. `Calendars_Alerts::relateAvailability()` runs the Places calls as the community user for that reason.
- A rule's `readyTime` is a do-not-disturb window. A person who wants one message a day or a week has `Calendars_Digest` (below), which uses a delivery rule and not the window.
- Streams notifies a person of a message only if they can read the stream's messages (level 35). The categories people follow are read level 25, so `config/plugin.json` sets `notifyReadLevel` to `relations` for `Streams/relatedTo` on `Streams/category`, which needs the Streams patch. Without it, followers are posted to and never notified, and nothing says why.
- With the node server running, a stream that comes back inside a `Streams.related` response can carry older counts than the cached one. A tool that refreshes on every `onFieldChanged` and fetches both a `relatedTo` and a `relatedFrom` can then loop until the stack overflows. `Calendars/availability/preview` ignores changes to counts and times for that reason.
- Alerts need the Places patch. Without it `Places_Nearby::forSubscribers()` takes the longitude cell width from the subscriber's row for both rows of its block, and an alert can miss an availability that is inside its distance. A block is still a little larger or smaller than the circle at its edge, so filter by distance when the exact answer matters.
- Two cancellations at the same instant can offer the same place twice. `going()` still refuses a booking past `peopleMax`.

### Telegram and the summary

```php
Calendars_Telegram::enabled();                       // the Telegram plugin is loaded and the app has a bot
Calendars_Telegram::status($userId);                 // enabled, linked, botUsername, url
Calendars_Telegram::link($user);                     // https://t.me/<bot>?start=intent-<token>, from a Users/authenticate intent; the person must be logged in with a session
Calendars_Telegram::unlink($userId);
Calendars_Telegram::send($userId, $html, $buttons);  // one message to the person's chat; false if not linked or Telegram refused
Calendars_Telegram::handleMessage($params);  handleCallback($params);   // false when the update is not for Calendars, and the handler passes it to the Telegram plugin
Calendars_Telegram::registerCommands();              // setMyCommands for the app's bot

Calendars_Digest::get($userId);                      // frequency (off, daily, weekly), since, sentAt
Calendars_Digest::set($userId, 'daily');             // keeps the choice and moves the delivery rules of the person's follows and alerts
Calendars_Digest::ruleFor($userId);                  // the rule to pass to Streams::subscribe, or null when each message is wanted as it comes
Calendars_Digest::collect($userId, $since);          // new services in followed providers and near alerts, each once, without the person's own
Calendars_Digest::send($userId, $now = null, $ignoreDue = false);   // 'telegram', 'email', 'none' (nothing new), or false (not due, off, or nobody could be reached)
Calendars_Digest::run();                             // every person who is due; scripts/CalendarsApp/digest.php calls it hourly
Calendars_Alerts::followed($userId, $communityId = null);   // provider ids that the person follows
Calendars_Directory::search(array('since' => $time, ...));   // only availabilities related to their provider category after $time
```

- Endpoints: `Calendars/telegram` (GET slot `telegram`: the status; POST: the status with `link`; DELETE: disconnects) and `Calendars/digest` (GET slot `digest`: `frequency` and the choices; POST needs `frequency`). Both need a logged-in user.
- The Telegram plugin's dispatcher authenticates the sender of an update (it makes a Qbix user for an account that has none, with ExternalFrom rows for the app id "" and for the app), and then tries `{module}/telegram/{updateType}/response` for the `module` in `Users/apps/telegram/<app>`, and only the first handler that exists runs. Calendars sets the module to `Calendars`, and its handlers call `Q::event('Telegram/telegram/message/response', $params)` for what they do not handle.
- A `/start intent-<token>` link attaches the Telegram account to the person who made the intent, taken from the session stored with the intent (`Users_Intent::newIntent` stores the requested session id only, so the person must be logged in on it). The Telegram plugin ignores an intent that is complete. Before that fix a used link attached a second account, which a test found. In a CLI test, set `$_COOKIE[Q_Config::get('Q', 'session', 'name', 'Q_sessionId')]` to `Q_Session::generateId()` and insert a `users_session` row with the user logged in; `tests/telegram/act.php link` does it.
- Delivery to Telegram goes through the Streams node server: `Streams_Message.prototype.deliver` tries the destinations of the rule `Streams/rules/deliver/<name>` in order and stops at the first that works. The app has `{"prepend": ["telegram"]}` on `default`, `invited` and `mentioned`. Telegram refusing a message (a blocked bot) falls through to the next destination. An empty list, as in `Streams/rules/deliver/digest`, delivers nowhere and is not an error, and the message stays in the stream.
- A subscription's rule is set when it is made (`Streams::subscribe` with `rule`), and only then: `Calendars_Digest::applyRules()` updates the rows of the follows and alerts that exist with `Streams_SubscriptionRule::update()`.
- The bot reads `Telegram/bot/apiUrl` (default `https://api.telegram.org`) in PHP and node, so tests use a mock (`tests/telegram/mock_bot_api.py`). No test has talked to the real Telegram.
- Not built: a Telegram group for an event. A summary can repeat an item that arrives in the same second as a run.

### Provider pages and the directory

```php
Calendars_Provider::ensure($providerId, $communityId);     // the page stream Calendars/provider/main, created and related to the category Calendars/providers/main when missing
Calendars_Provider::fetch($providerId);                    // the page, or null
Calendars_Provider::canEdit($userId, $providerId);         // the provider, or an administrator of the community when the provider is the community
Calendars_Provider::update($userId, $providerId, array('tagline' => '...', 'about' => '...', 'brand' => array('accent' => '#1a7f5a', 'font' => 'serif', 'logo' => 'data:image/png;base64,...')));
Calendars_Provider::style($brand);                         // 'accent' => ..., becomes '--accent:#1a7f5a;--accent-soft:...;--on-accent:#ffffff;...'
Calendars_Provider::export($providerId, $viewerId);        // name, tagline, about, brand (image addresses), style, canEdit, exists, rating, demand, inDemand, url
Calendars_Provider::page($providerId, $viewerId);          // export() plus services, servicesTotal and reviews
Calendars_Provider::suggestBrand('https://example.com');   // colors and a font key from the site's analysis; throws without a browser on the server
Calendars_Provider::countBooking($stream, $count = 1);     // adds to the stream's demand for today, in a transaction on the row as it is in the database
Calendars_Provider::demand($stream, $now = null);          // the bookings of the last demandDays days

Calendars_Directory::search(array(
	'q' => 'dog walk', 'interest' => 'pets', 'category' => 'Pets', 'near' => array(40.7, -74.0), 'meters' => 5000, 'inPersonOnly' => true,
	'minRating' => 4, 'minPrice' => 0, 'maxPrice' => 30, 'free' => false, 'inDemand' => false,
	'view' => 'services' /* or 'providers' */, 'sort' => 'distance', 'providerId' => null, 'offset' => 0, 'limit' => 12, 'facets' => true
));   // view, items, total, offset, limit, and facets when asked
Calendars_Directory::optionsFromRequest($_REQUEST);        // the same options from request fields, with strings, numbers and booleans checked
Calendars_Directory::distance($lat1, $lng1, $lat2, $lng2); // meters, haversine
```

- Endpoints: `Calendars/directory` (GET slot `directory`, the options above as request fields, with `latitude` and `longitude` for `near`), `Calendars/provider` (GET slot `provider`; PUT `tagline`, `about` and `brand`, which may be a JSON string; POST `site` for a suggested brand, slot `brand`). The pages are `Calendars/provider/:providerId` and `Calendars/find`.
- Tools: `Calendars/provider` (`providerId`), `Calendars/provider/edit` (`providerId`, `page`, events `onSaved`, `onCancel`, `onPreview`) and `Calendars/directory` (`facets`, `providerId`, `interest`). `Q.Calendars.Directory.card(item, text)` draws a service the way both lists do, and `directory.js` is loaded by `provider.js` for it.
- The brand holds only the keys `accent`, `ink`, `background`, `font`, `site`, `logo` and `cover`. An empty value removes a key, and a key that is not sent stays. `font` must be a key of `Calendars/providers/fonts`. `logo` and `cover` must be a data URI (saved) or a path that `isImagePath()` accepts, which is a path under the same provider's own upload folder. Anything else throws `Q_Exception_WrongValue`, and nothing the provider writes reaches the page as CSS or HTML: text is stored without tags, and the style is built from values that were checked.
- `suggestBrand()` accepts http and https addresses, looks the host up once, and refuses a private or reserved address. A host that changes its answer between that lookup and the browser's request is not caught, so run the analysis in a browser that cannot reach the private network.
- Items carry `bookUrl`, which is `Communities/services?availability={publisherId}/{streamName}` when the Communities plugin is loaded and null otherwise. The Communities `availabilities.js` column opens that availability's reservation sheet when the page is opened with the query.
- An availability has the picture of its type until somebody gives it one, and that file does not exist for every site. The directory uses the service's own picture in that case, and none when neither has one.
- Distance is computed in PHP from each candidate's `location` attribute. An availability without a place is kept only if it is online and the search is not `inPersonOnly`, and it sorts after the ones that have a distance. A search reads at most `Calendars/directory/candidatesMax` candidates.
- Streams come from the database with `ignoreCache()` in the directory (`publicStreams()`), because `Streams::fetchPublicStreams()` can serve a cached copy and a booking count is read there.
- `countBooking()` writes the counter alone, in a transaction that begins with a write so that SQLite takes its write lock before it reads, and retries when the database refuses the write. Do not call `$stream->setAttribute('demand', ...)->save()` from a copy that was read earlier: it overwrites everything that changed since.
- `Calendars/after/Calendars_event_going` counts a customer's booking once, when they join. A participant whose role includes anything besides `registered` (staff, speaker) is not counted, and nor is the provider or the publisher of the event. A cancellation does not take the count back, and booking again counts again. A failure to write the count is logged and does not undo the booking.
- Rating and reviews come from the app: `Calendars.ratings.service` and `.provider` name the `Users_Vote` types, and `Calendars.providers.reviewRelation` names the relation of review streams (with the attributes `rating` and `reviewerId`) to the page. With them null, the page shows "Not rated yet" and no reviews.

### Online and hybrid events

```php
// an availability held in person, online or both: the option "mode"
Calendars_Availability::aggregate(array('template' => ..., 'timeSlots' => ..., 'mode' => 'hybrid',
	'location' => array('placeId' => ...), 'teleconference' => true, 'teleconferenceUrl' => 'https://...' /* or none: a room here */), true);
Calendars_Online::modeOf($stream);            // 'inPerson', 'online' or 'hybrid', from the attribute mode or else from the place and the online part
Calendars_Online::offered($stream);           // the ways to attend: array('inPerson'), array('online') or both
Calendars_Online::chooseAttend($stream, $requested);  // 'inPerson' or 'online'; null gives in person for a hybrid event; throws Q_Exception_WrongValue for a way not offered
Calendars_Event::going($event, $userId, 'yes', array('attend' => 'online'));   // stored as the participant extra "attend"
Calendars_Online::attendOf($event, $userId);  // the way a person attends, or null
Calendars_Online::status($event, $userId);    // online, mode, attend, going, host, canJoin, reason, opensAt, closesAt, joined, hasLink, roomReady
Calendars_Online::join($event, $userId);      // array('kind' => 'url', 'url' => ...) or array('kind' => 'room', 'publisherId' => ..., 'streamName' => ...); throws Calendars_Exception_Join with ->reason
Calendars_Online::window($event, $host);      // opensAt and closesAt (timestamps)
Calendars_Online::roomsAvailable();           // whether Media_WebRTC can make a room on this server
```

- `Calendars/event` POST and `Calendars_Availability::createEvents()` take `attend`. `createEvents` reads the mode from the availability and ignores the place of an online one, and sets the event's `teleconference` to the link, "online" or null.
- `Calendars_Event::create()` makes a Media room only when it is given `teleconferenceData` (an array). A room for an availability's event is made lazily when the first host joins.
- Reasons `Calendars_Online::status()` gives when `canJoin` is false: `notOnline`, `notGoing`, `inPerson`, `unpaid`, `closed`, `proposed`, `early`, `ended`. `join()` adds `noRoom` (a host, and this server cannot make a room) and `notOpen` (a person who booked, and no host has opened the room yet). Their texts are in `Calendars/content` under `online.reasons`.
- The tool `Calendars/join` (`publisherId`, `eventId` or `streamName`, events `onJoin` and `onChange`) is embedded in the event tool when the event has a `mode` other than `inPerson`. An event with no `mode` attribute keeps the Media plugin's button (`show.webrtc`). The attendance data has `attend` for each person of an event held online.
- The Calendars app prices the way of attending with a pricing rule of kind `mode`. A plugin that prices bookings reads `attend` from the pricing context.
- Not built: recording a session to the AI plugin for a transcript and notes.

### Rounds (breakout rooms, speed dating, roaming)

```php
Calendars_Program::start($event, $hostId, array('preset' => 'speedDating', 'rounds' => 3, 'seconds' => 240, 'countdown' => 15, 'gap' => 15, 'mode' => 'forced'));
Calendars_Program::status($event, $userId);    // exists, state, plan, timeline, phase, mine (the person's rounds), tables (for a host, or when openTables), now, startedAt
Calendars_Program::adjust($event, $hostId, 60);      // add a minute to the round that is on; a negative number shortens it, and the server clamps to now + 1
Calendars_Program::replan($event, $hostId);          // group the rounds still to come again, from who is in the room now
Calendars_Program::move($event, $hostId, $userId, $index, $table);   // grouping "manual": put one person at a table for a round
Calendars_Program::mark($event, $userId, $partnerId, true);          // a yes or no for a partner of a round that has started
Calendars_Program::matches($event, $userId);         // the partners who said yes and were said yes to
Calendars_Program::end($event, $hostId);
```

- Options of a plan: `preset` (`breakout`, `interest`, `speedDating`, `roaming`; config `Calendars/program/presets`), `mode` (`forced`, `invite`, `roaming`), `grouping` (`size`, `interest`, `pairs`, `manual`), `size` (1 to 50), `rounds` (0 to 30; 0 with `pairs` means everybody meets everybody), `seconds` (1 to 14400), `countdown` and `gap` (0 to 600), `roster` (`joined` or `going`), and the booleans `stayAtEnd`, `allowRepeats`, `includeHosts`, `openTables`. A boolean that is not given is false. `roaming` forces one round of no length and no countdown.
- The program is the stream `Calendars/program/<event>` (publisher: the event's publisher; related to the event by `Calendars/event/program`), not a `Calendars/calendar`. A person's rounds are in the private stream `Calendars/schedule/<event>`. A table is a `Media/webrtc` room related to the program by `Calendars/program/table`, reused by its position from round to round. Speed dates are not events; a breakout that belongs in a conference programme is.
- Attribute limit 1023 and content limit 4095: the plan and the timeline are kept short, and a schedule that would be too long is refused with the reason `tooBig`.
- Endpoint `Calendars/program`: GET slot `program` is `status()`. POST needs `action` (`start`, `end`, `extend` with `seconds`, `replan`, `move`, `mark`, `matches`) and always sets the slot `result`; a request that names a slot with no value gets a 424.
- The tool `Calendars/program` (`publisherId`, `streamName`) is embedded in the event page for an online or hybrid event. It moves the person with `Q.Calendars.conference.switchTo()` (the conference that the `Calendars/join` tool keeps), draws the countdown over the page, and offers a button where the mode is `invite` or the conference cannot switch.
- Not built: moving a person between rooms in a real call was not run (the browser tests stand in for the conference), and a breakout that is its own event is made by hand.

### Presence (the signed record of who was there)

```php
Calendars_Presence::joined($event, $userId);                      // opens an interval; Calendars_Online::join calls it
Calendars_Presence::beat($event, $userId, array('covered' => 15, 'face' => 12, 'attention' => 9, 'match' => 10, 'streak' => 12, 'best' => 12));
Calendars_Presence::left($event, $userId);
Calendars_Presence::status($event, $viewerId);                    // mine; and for a host people, aggregate and settings (viewers: who is sent the live numbers)
Calendars_Presence::receipt($event, $userId);                     // array('receipt' => ..., 'signature' => HMAC)
Calendars_Presence::verify($receipt, $signature);
Calendars_Presence::configure($event, $hostId, array('track' => array('face', 'attention', 'match'), 'hostSees' => 'both'));
Calendars_Presence::vtt($record, $startAt);                       // WebVTT metadata, one cue a minute
```

- The record is the content of the private stream `Calendars/presence/<event>` that the person publishes: `i` intervals, `o` open, `t` last beat, `c f a m` seconds of camera, face, attention and match, `r` longest streak, `u` streak now, `w` bucket seconds, `s` the series `[bucketStart, covered, face, attention, match]`. At most 40 intervals (the smallest gaps are merged) and 90 buckets (merged in pairs, `w` doubles).
- A beat cannot claim more than passed: `covered` is capped at the seconds since the last beat plus 2, `face` and `attention` at `covered`, `match` at `face`, and a streak at the one before plus the seconds with a face. A gap over `Calendars/presence/maxGapSeconds` (45) starts a new interval.
- The signature is `Q_Utils::signature('Calendars/receipt/v1|' . canonical JSON)`: an HMAC with the server's secret, keys in sorted order. It proves the server made the receipt, not that the page's numbers about the face are true.
- `hostSees` is the event attribute `presence.hostSees`, else config `Calendars/presence/hostSees` (`both`, `each`, `aggregate`; `both` by default). With `aggregate`, `settings.viewers` is empty and the pages send no live numbers.
- Endpoint `Calendars/presence`: GET slots `presence` (status), `receipt` and `vtt` (a host may pass `userId`); POST `action` of `beat` (`sample` as JSON), `joined`, `left`, `configure` (`track`, `hostSees`) or `verify` (`receipt`, `signature`).
- Browser: `Calendars.Presence.Session` (js/presence.js) takes a source with `start`, `stop` and `measure() -> {ready, face, gaze, match}`. `Presence.cameraSource()` uses `Users.Faces`, `Users.Eyes` and face-api.js (from the Streams plugin) for the match; `Presence.sourceFor()` is where a page picks another. The `Calendars/join` tool starts a session after the room opens (`startPresence()`), asks first when the event measures something, and the tool `Calendars/presence` is the host's and the person's panel.
- Live numbers are sent straight to the data channel of each person in `settings.viewers`, never through `sendDataTrackMessage` without a target, which sends to everybody when the channel it was given is not open. The Media plugin lets a `presence` message through `processDataTrackMessage`.
- Not built: eye tracking was not run (WebGazer and BlazeFace need models this sandbox cannot fetch), the face template of a real photo was not computed (no photo was available; the networks and the face-less case were run), and nothing attests to the person's connection from the media server.

### Deals (events that run only if enough people book)

```php
// an availability: peopleMin of 2 or more, and dealHours (a whole number from 1 to Calendars.deals.hoursMax)
Calendars_Availability::aggregate(array('template' => ..., 'timeSlots' => ..., 'peopleMin' => 3, 'peopleMax' => 12,
	'dealHours' => 24, 'dealConfirmAt' => 'minimum' /* or 'deadline' */), true);   // an unusable dealHours throws Q_Exception_WrongValue; dealHours => '' removes the deal
Calendars_Deal::normalize(array('hours' => 24, 'confirmAt' => 'minimum'));     // the settings, or null
Calendars_Deal::applySettings($service, 24, 'deadline');                         // sets the attribute on a service (you save it); its availabilities inherit it. Empty hours clears it
Calendars_Deal::state($event);        // 'proposed', 'confirmed', 'failed', or null for an event that is no deal
Calendars_Deal::status($event);       // state, minimum, booked, missing, hours, confirmAt, deadline, startTime, open, refundable
Calendars_Deal::evaluate($event);     // confirms it at the minimum, fails it at the deadline, and returns the state
Calendars_Deal::sweep();              // evaluate() for every proposed event, then closes failed events left open: checked, confirmed, failed, closed, proposed, late, errors
Calendars_Deal::slotOpen($availability, $startTime);   // false once the decision time of that slot has passed
Calendars_Deal::assertOpen($event);   // throws Calendars_Exception_DealClosed when it is closed to bookings
```

- The attributes of an event are `deal` (copied from the availability when the event is made), `dealState`, `dealDecided`, `dealNudged` and `dealClosing`. Change them only through `Calendars_Deal::change($event, function (&$attributes) { ... return true; })`, which is a compare-and-set on the row that retries, so two requests deciding the same event do not both act on it.
- `Calendars_Deal::evaluate()` is called by `assertOpen()` (so before a booking is taken), by the hooks `Calendars/after/Calendars_event_going` and `Calendars/after/Calendars_event_relatedParticipants` after a booking, by the `Calendars/deal` endpoint, and by `sweep()`. It confirms an event at the minimum, or at the decision time when `confirmAt` is `deadline`, and fails it at the decision time under the minimum. After the start it never fails an event, because leaving refunds nothing then; `sweep()` counts that event as `late`.
- `Calendars_Deal::fail()` marks the event failed and, in the same write, claims the closing with `dealClosing` (when the event has not started), tells everyone and closes it itself. `closeFailed()` is for a sweep that finds a failed event still open: it reads the row first and returns at once when the claim is younger than 300 seconds, and otherwise claims the event with `dealClosing` (a claim older than 300 seconds is taken over) and closes it. Closing makes every participant leave through the same path as a cancellation, in full, because `Calendars_Event::refundPercent()` returns 100 while an event is `proposed` and a closed event refunds in full.
- `Calendars_Event::going()` refuses a customer on an event whose time to decide has passed (`assertOpen()`). It does not refuse the publisher or an administrator, or a booking made with `skipPayment`.
- `$params['quote'] = true` in `Calendars_Availability::createEvents()` makes the payment check describe a closed deal in `dealNotes` and not throw, so a reservation sheet can say so.
- Messages: `Calendars/deal` on the event, with `instructions.state`; `Calendars/deal/confirmed`, `Calendars/deal/failed` and `Calendars/deal/near` in each person's reminders; `Calendars/deal/near` as a message of the category `Calendars/availabilities/{providerId}` for the followers.
- `scripts/Calendars/deals.php` runs from cron (an app can have a launcher that defines `RUNNING_FROM_APP`, as `CalendarsApp/scripts/Calendars/deals.php` does).
- Tool `Calendars/deal` (`publisherId`, `eventId` or `streamName`, event `onChange`) and endpoint `Calendars/deal`. The event tool embeds it when the event has a `dealState`.
- Evaluating a deal posts the nudge when few places are missing. `Calendars/after/Calendars_event_going` also counts the booking as demand.

---

## 7. CSV Import

```php
// Import events from CSV via task stream
Calendars_Event::import($taskStream);
// $taskStream->instructions = JSON array of CSV rows
// Required columns: event_title, interest, venue_address, start_time
// Optional: end_time, venue_name, venue_area, event_image_url, contact,
//           event_description, tickets_url, speaker, leader
// Multiple start_time values (newline-separated) create multiple events
// Duplicate detection: same title + location + startTime = update, not create
// Posts Streams/task/progress messages during processing
```

---

## 8. Reminders & Calendar Export

```php
// Reminder config (seconds before event):
// 86400 (24hr), 18000 (5hr), 7200 (2hr), 3600 (1hr), 600 (5min)
// Cron: scripts/Calendars/reminders.php posts Calendars/reminder messages

// ICS export routes:
// {publisherId}/{eventId}/add.ics → single event ICS file
// {publisherId}/{eventId}/add.gcal → Google Calendar link
// Calendars/personal/{userId}.ics → full personal calendar (capability-protected)

// Generate RRULE for recurring event
$rrule = Calendars_Event::recurrenceRule($publisherId, $streamName, $userId);
// Returns: "RRULE:FREQ=WEEKLY;BYDAY=MO,WE,FR" or null

// Reschedule an event (shifts affected events in the calendar)
$event = Calendars_Event::reschedule($publisherId, $streamName, $newStartTime, array(
    'asUserId' => $userId
));
// Updates startTime/endTime on the event AND shifts other events
// in the same calendar that fall between old and new times
```

---

## 9. WebRTC & Livestream

```php
// Events with teleconference=true get a Media/webrtc room auto-created
// Related via 'Calendars/event/webrtc'

// Post notification to event about teleconference state
Media_WebRTC::postEventMessage($webrtcStream, 'join');   // first join → started
Media_WebRTC::postEventMessage($webrtcStream, 'leave');  // last leave → ended
// Message types: Calendars/event/webrtc/started, Calendars/event/webrtc/ended
//                Media/livestream/started, Media/livestream/ended
```

---

## 10. Utility Methods

```php
// Default event duration from config
$seconds = Calendars_Event::defaultDuration();  // default 7200 (2 hours)

// Calculate start time from local datetime + location
$timestamp = Calendars_Event::calculateStartTime('2024-03-15 18:00', $locationStream);
// Uses location's timeZone attribute for conversion

// Calculate duration
$seconds = Calendars_Event::calculateDuration('2024-03-15 18:00', '2024-03-15 20:00');

// Get event interests (related Streams/interest streams)
$interests = Calendars_Event::getInterests($eventStream);
// Returns array of {publisherId, name, title}

// Get event location (from related Places/location + Places/area)
$location = Calendars_Event::getLocation($eventStream);
// Returns: publisherId, name, venue, address, latitude, longitude, timeZone, area

// Get availability from event
$availability = Calendars_Event::getAvailability($eventStream);
// Get service from event (via availability)
$service = Calendars_Event::getService($eventStream);

// Get nearest date from time slots
$dates = Calendars_Event::getNearestDate($timeSlots, $locationStream);
// Returns [startTimestamp, endTimestamp] for next matching slot

// Relate event to community calendar
Calendars_Event::relateToCommunity($eventStream, $communityId);
```

---

## 11. Common Mistakes

| Wrong | Right |
|-------|-------|
| Creating events with `Streams::create()` directly | Use `Calendars_Event::create()` — handles location, interests, calendar relations, recurring, payment, icon import |
| Setting going state by modifying participant extra | Use `Calendars_Event::going()` — handles payment, capacity, roles, recurring, subscriptions |
| Using `startTime` in local timezone | `startTime`/`endTime` are always UTC unix timestamps; use `localStartDateTime` + `placeId` for timezone conversion |
| Forgetting `timezoneName` when no `placeId` | If no location, must pass `timezoneName` (e.g. "America/New_York") |
| Creating recurring events manually | Use `Calendars_Recurring::makeRecurring()` — creates category stream, sets up participant preferences |
| Checking payment status on participant directly | Use `Assets_Credits::getPaymentsInfo($userId, $stream)` — the canonical payment check |
| Accessing `calendars_event` table directly for location | Use `Calendars_Event::getLocation()` or `Places_Location::fromStream()` — the table is a denormalized cache |
| Creating availabilities without Assets/service template | Availability requires a `template` param pointing to an `Assets/service` stream |
| Assuming `going('yes')` always sets going to 'yes' | If payment required and insufficient credits, going is set to 'maybe' with a paymentIntent |
| Relating related participants one at a time with `relateParticipants()` | It replaces the user's set. Pass the existing and the new related participants in one call |
| Refunding the full amount paid on cancellation | Use `Calendars_Event::refundAmount($event, $net)`, which applies the cancellation schedule and the host-cancels override |
| Treating every refund on a paid event as a cancellation | Only reason `LeftPaidStream` is. `GroupDiscount` and `ReviewRefund` leave the user on the event |
| Closing a deal that failed with `$event->close()`, or setting `dealState` with `setAttribute()` and `save()` | Use `Calendars_Deal::fail()` or `closeFailed()`, and `Calendars_Deal::change()` for any attribute of a deal, which claim and compare before they write |
| Writing `$x = a or b` or `$x = a and b` in PHP | `=` binds tighter than `or` and `and`, so `$x` gets only `a`. Write `||` and `&&` when the result is assigned |

---

## 12. Key Schema

### calendars_event (extends Calendars/event streams)
```sql
publisherId  varbinary(31)   PK
streamName   varbinary(255)  PK
interests    varchar(2046)   NULL  -- JSON: [{publisherId, name, title}, ...]
location     varchar(1023)   NULL  -- JSON: {publisherId, name, venue, address, lat, lon, timeZone, area}
```

**No other custom tables.** All other data is stored in:
- **Stream attributes:** startTime, endTime, timezoneName, venue, payment, peopleMin/Max, timeSlots, location
- **Participant extras:** going (yes/no/maybe), startTime, period, days, startDate, endDate, relatedParticipants, paidRelatedParticipants (stream names of related participants already paid for), role
- **Relations:** events→calendar (weight=startTime), events→recurring, events→availability, events→location, events→interest, related participant→event (type Calendars/relatedParticipant)

---

## 13. Configuration Reference

```
Calendars.events.defaults.duration = 7200        — default event duration (seconds)
Calendars.events.defaults.peopleMin = 0          — default min attendees
Calendars.events.defaults.peopleMax = 100        — default max attendees
Calendars.events.defaults.payment.*              — amountMin, amountMax, currency
Calendars.events.admins                          — roles that can manage events
Calendars.events.staffAccess                     — label => admin level that each label gets on a new event; Calendars/staff, organizers and matchmakers at 30 (manage); 0 leaves a label out
Calendars.checkin.skipGames                      — true keeps a check-in from also recording an arrival with the Games plugin (default false)
Calendars.cancellation.schedule                  — cancellation tiers [{hoursBefore, percent}], none by default
Calendars.alerts.max                             — alerts a customer may have (default 20)
Calendars.telegram.meters / limit                — how far /near looks (10000) and how many services it lists (5)
Calendars.digest.max                             — services shown in one summary (8)
Calendars.program.presets / maxRounds / maxPeople / tableTitle — the plans of the rounds, the most rounds (30) and people (400), and the title of a table ("Table {n}")
Calendars.deals.hoursMax                         — the longest time before the start that an availability can ask for a decision (720)
Calendars.deals.confirmAt                        — "minimum" confirms an event the moment it has enough people, "deadline" waits for the decision time (default "minimum")
Calendars.deals.nudgeWhenMissing                 — tell the people who booked and the provider's followers when this many places or fewer are missing (default 2)
Calendars.online.joinOpensMinutes                — people who booked can join this many minutes before the start (10)
Calendars.online.hostOpensMinutes                — the provider, staff and administrators can join, and open the room, this many minutes before it (30)
Calendars.online.keepOpenMinutes                 — the join button stays this long after the end (0)
Calendars.providers.taglineMax / aboutMax        — the longest tagline (140) and about text (4000) of a provider's page
Calendars.providers.imageMaxBytes                — the largest logo or cover that is accepted, before it is cut (4000000)
Calendars.providers.servicesLimit / reviewsLimit — services (24) and reviews (5) listed on a provider's page
Calendars.providers.reviewRelation               — relation type of the review streams related to a provider's page (null: no reviews shown)
Calendars.providers.fonts                        — key => font stack; the keys a provider can choose from (sans, serif, rounded, mono)
Calendars.directory.limit / limitMax             — page size of a search (12) and the most a request may ask for (50)
Calendars.directory.candidatesMax                — availabilities a search reads before it filters (2000)
Calendars.directory.inDemandMin / demandDays     — bookings in the last demandDays (30) that make a service or provider "in demand" (3)
Calendars.ratings.service / provider             — the Users_Vote types whose Users_Total gives a rating (null: no ratings)
Calendars.waitlist.holdSeconds                   — how long a free place is held for the person offered it (default 3600)
Calendars.waitlist.skipOver                      — true passes over a person whose group does not fit the free places (default false)
Assets.service.relatedParticipants.<streamType>  — {streamName, relationType}; turns related participants on for that stream type
Calendars.relatedParticipants.labels            — default label set, kind => {singular, plural, icon, priceFactor, max} (Kid/Kids, Pet/Pets, Guest/Guests)
Calendars.relatedParticipants.dropOff           — whether the customer leaves related participants and takes no place, when no stream says (default false)
Calendars.event.reminders                        — reminder intervals {seconds: {selected: bool}}
Calendars.event.templateStyle                    — 'classic', 'tall', or 'square'
Calendars.event.hideLocationIfNotPaid            — hide venue until user pays
Calendars.event.icon.search                      — image search services for event icons
Calendars.newEvent.location                      — show location picker in composer
Calendars.newEvent.teleconference                — show teleconference toggle
Calendars.user.calendars.alerts.minutes          — personal calendar alert lead time
```