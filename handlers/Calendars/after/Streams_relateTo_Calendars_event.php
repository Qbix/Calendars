<?php
function Calendars_after_Streams_relateTo_Calendars_event ($params) {
	$event = $params['category'];
	$toPublisherId = $event->publisherId;
	$toStreamName = $event->name;

	$stream = $params['stream'];
	$fromPublisherId = $stream->publisherId;
	$fromStreamName = $stream->name;

	// check if related stream type belong to the list of paid stream types
	$fromStreamType = $stream->type;
	$paidStreamTypes = Q_Config::get("Assets", "service", "relatedParticipants", null);
	if (!is_array($paidStreamTypes) || !in_array($fromStreamType, array_keys($paidStreamTypes))) {
		return true;
	}

	// check if stream payment required
	$amount = Q::ifset($event->getAttribute("payment"), "amount", null);
	$currency = Q::ifset($event->getAttribute("payment"), "currency", null);
	$isPublisher = $stream->publisherId == $event->publisherId;
	$isAdmin = Calendars_Event::isAdmin($stream->publisherId, $event->getAttribute("communityId"));
	if (!$amount || !$currency) {
		return true;
	}

	// if user not participating to event, don't spend credits
	// will spend when user participated
	$participant = new Streams_Participant();
	$participant->publisherId = $event->publisherId;
	$participant->streamName = $event->name;
	$participant->userId = $stream->publisherId;
	$participant->state = 'participating';
	if (!$participant->retrieve()) {
		return true;
	}

	if ($isPublisher || $isAdmin) {
		Streams_Message::post($stream->publisherId, $stream->publisherId, "Calendars/user/reminders", array(
			"type" => "Calendars/payment/skip",
			"instructions" => array(
				"publisherId" => $event->publisherId,
				"streamName" => $event->name,
				"reason" => $isPublisher ? "publisher" : "admin"
			)
		), true);

		return true;
	}

	if (class_exists("Assets")) {
		// Charge on the server through the Assets payment gate. It converts the
		// event's price to credits, tops the user up via their payment method if
		// they are short (autoCharge), and transfers the credits to the event
		// publisher so leaving before the event can refund them (see
		// Calendars/after/Streams_unrelateTo_Calendars_event). The price and
		// currency come from the event stream, never from the client.
		//
		// Previously this called Assets_Credits::spend() with the arguments in
		// the wrong positions (amount where communityId goes, the reason string
		// where the amount goes, and so on) and burned the credits, so refunds
		// had nothing to draw from.
		$result = Assets::pay(
			$event->getAttribute("communityId") ?: null,
			$stream->publisherId, // the registering user pays
			$amount,              // event price, in the event's own currency
			Assets::JOINED_PAID_STREAM,
			array(
				"currency"        => $currency,
				"toUserId"        => $event->publisherId, // holder; refundable
				"toPublisherId"   => $toPublisherId,
				"toStreamName"    => $toStreamName,
				"fromPublisherId" => $fromPublisherId,
				"fromStreamName"  => $fromStreamName,
				"autoCharge"      => true
			)
		);
		if (empty($result["success"])) {
			throw new Assets_Exception_NotEnoughCredits(array(
				"missing" => Q::ifset($result, "details", "needCredits", $amount)
			));
		}
	}
}