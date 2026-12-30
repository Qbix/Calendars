<?php

function Calendars_after_Streams_unrelateTo_Calendars_event($params)
{
	$rel = $params['relatedTo'];

	if (is_array($rel)) {
		foreach ($rel as $item) {
			Calendars_after_Streams_unrelateTo_Calendars_event(array('relatedTo' => $item));
		}
		return true;
	}

	// Fetch event
	$event = Streams_Stream::fetch(
		$rel->toPublisherId,
		$rel->toPublisherId,
		$rel->toStreamName
	);

	// No refund after event start. Before it, the amount depends on the time left
	// when a cancellation schedule is configured (Calendars_Event::refundAmount).
	if ((int)$event->getAttribute('startTime') <= time()) {
		return true;
	}

	// Lookup the payment previously made
	$payments = Assets_Credits::getPaymentsInfo(
		$rel->fromPublisherId,
		array('publisherId' => $rel->toPublisherId,   'streamName' => $rel->toStreamName),
		array('publisherId' => $rel->fromPublisherId, 'streamName' => $rel->fromStreamName)
	);

	if (!$payments["conclusion"]["amount"]) {
		return true;
	}
	$net = $payments["conclusion"]["amount"] - Q::ifset($payments, "conclusion", "refunded", 0);
	if ($net <= 0) {
		return true;
	}

	// Refund FROM event publisher TO the user, less any fee the cancellation schedule keeps
	Assets_Credits::refund(
		null,                      // community
        Calendars_Event::refundAmount($event, $net),   // amount
		Assets::LEFT_PAID_STREAM,  // reason
        $payments["conclusion"]["toUserId"],           // fromUserId (publisher or host)
        $payments["conclusion"]["fromUserId"],         // toUserId (registered)
		array(
			'toPublisherId'   => $rel->toPublisherId,
			'toStreamName'    => $rel->toStreamName,
			'fromPublisherId' => $rel->fromPublisherId,
			'fromStreamName'  => $rel->fromStreamName
		)
	);

	return true;
}
