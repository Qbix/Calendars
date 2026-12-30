<?php

function Calendars_after_Streams_leave($params)
{
	$asUserId    = $params['asUserId'];     // user leaving
	$publisherId = $params['publisherId'];  // event publisher
	$streams     = $params['streams'];      // array of Streams_Stream objects
	$participants = $params['participants'];

	// release whatever the guest signed up for in the event's extensions
	foreach ($streams as $stream) {
		if ($stream->type === 'Calendars/event') {
			Calendars_Extension::leaveAll($stream, $asUserId);
		}
	}

	if (!class_exists('Assets_Credits')) {
		return true;
	}

	foreach ($streams as $stream) {

		// Only refund for Calendars/event streams
		if ($stream->type !== 'Calendars/event') {
			continue;
		}


		// Fetch event in proper viewer context
		$event = Streams_Stream::fetch(
			$asUserId,
			$stream->publisherId,
			$stream->name
		);

		// No refunds after event start
		$start = (int) $event->getAttribute('startTime');
		if ($start && $start <= time()) {
			continue;
		}

		// Look up historical payment that has not been refunded yet
		$payments = Assets_Credits::getPaymentsInfo(
			$asUserId,
			array(
				'publisherId' => $stream->publisherId,
				'streamName'  => $stream->name
			)
		);

		// what was paid and not refunded since, less the fee the cancellation schedule keeps (none by default)
		$net = $payments['conclusion']['amount'] - Q::ifset($payments, 'conclusion', 'refunded', 0);
		if (!$payments['conclusion']['amount'] || $net <= 0) {
			continue; // no payment OR already refunded
		}
		$refund = Calendars_Event::refundAmount($event, $net);

		// Refund FROM event host to TO the registered. A refund of 0 is still recorded, because
		// a cancellation row is what makes a later booking of the same event pay again.
		Assets_Credits::refund(
			null,                      // community
			$refund,                   // what the schedule gives back of the amount paid
			Assets::LEFT_PAID_STREAM,  // refund reason
            $payments['conclusion']['toUserId'],        // event publisher (receiver of original payment)
            $payments['conclusion']['fromUserId'],      // registered
			array(
				'fromPublisherId' => $event->publisherId,
				'fromStreamName'  => $event->name,
				'fromStreamTitle' => $event->title
			)
		);
	}

	return true;
}
