/**
 * Calendars plugin's front end code
 *
 * @module Calendars
 * @class Calendars
 */
"use strict";
/* jshint -W014 */
(function(Q, $) {

var Places = Q.Places;
var Calendars = Q.Calendars = Q.plugins.Calendars = {};

/**
 * Lower the first letter of a label so it reads in the middle of a sentence ("Kids" becomes "kids").
 * A label that starts like an acronym ("VIPs") is left alone.
 * @method lowerFirst
 * @static
 * @param {String} word
 * @return {String}
 */
Calendars.lowerFirst = function (word) {
	word = String(word || '');
	return (word.length > 1 && word[1] === word[1].toUpperCase() && word[1] !== word[1].toLowerCase())
		? word : word.charAt(0).toLowerCase() + word.slice(1);
};

/**
 * Whether a teleconference attribute says there is an online part. A script may have saved it as the
 * boolean true, the form saves the string "true", an event holds an external link or "online".
 * @method isOnline
 * @static
 * @param {mixed} value
 * @return {Boolean}
 */
Calendars.isOnline = function (value) {
	return value === true || value === 'true' || value === 'online'
		|| (typeof value === 'string' && /^https?:\/\//i.test(value));
};

/**
 * How an availability or event stream is held: "inPerson", "online" or "hybrid".
 * A stream made before there was a mode gets the one its place and online part give.
 * @method availabilityMode
 * @static
 * @param {Streams.Stream} stream
 * @return {String}
 */
Calendars.availabilityMode = function (stream) {
	var mode = stream.getAttribute('mode');
	if (mode === 'inPerson' || mode === 'online' || mode === 'hybrid') {
		return mode;
	}
	var online = Calendars.isOnline(stream.getAttribute('teleconference'))
		|| Calendars.isOnline(stream.getAttribute('livestream'));
	var place = !!stream.getAttribute('location');
	return !online ? 'inPerson' : (place ? 'hybrid' : 'online');
};

Calendars.Event = {
	weekdays: [
		'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'
	],
	/**
	 * Add/delete events to/from native calendar.
	 * @method handleCalendar
	 * @static
	 * @param {String} publisherId Event stream publisher id
	 * @param {String} eventId Last part of event stream name (Calendars/event/[eventId])
	 * @param {String} action What need to do (add, delete)
	 */
	handleCalendar: function (publisherId, eventId, action) {
		var validActions = ["add", "delete"];

		if (validActions.indexOf(action) < 0) {
			return console.warn("action can be only " + validActions.join(','));
		}

		var path = ['addToCalendar', 'added', publisherId, eventId];
		var cache = Q.Cache.local('Calendars');
		var added = cache.get(path);

		if ( action === "delete" && !added ) {
			// we don't check when action === 'add',
			// because we always don't know if user really added it
			return;
		}

		// action complete handler
		var onComplete = new Q.Event(function () {
			if (action === "add") {
				cache.set(path, true);
			} else if (action === "delete") {
				cache.remove(path);
			}
		});

		// for web
		if (!Q.info.isCordova) {
			var src = publisherId + '/' + eventId;
			if (action === 'add') {
				if (Q.info.platform === 'ios') {
					src = src + '/add.ics';
				} else { // if (Q.info.platform === 'android') {
					src = src + '/add.gcal';
				}
			} else if (action === "delete") {
				if (Q.info.platform === 'ios') {
					src = src + '/delete.ics';
				} else if (Q.info.platform === 'android') {
					src = src + '/delete.gcal';
				}
			}

			// set time zone
			src += '?timeZone=' + Intl.DateTimeFormat().resolvedOptions().timeZone;

			src = Q.url(src);

			var iframe = document.createElement('iframe');
			iframe.setAttribute('src', src);
			iframe.setAttribute("style", "display: none;");
			Q.addEventListener(iframe, 'load', function _Q_formPost_loaded() {
				Q.removeElement(iframe);
			});
			document.body.appendChild(iframe);
			Q.handle(onComplete);

			if (Q.info.platform !== 'ios') {
				// try opening a google calendar link in a new tab,
				// especially works on android where people are likely
				// to have a calendar app that can handle it
				window.open(src, '_blank');	
			}

			return;
		}

		var pipe = new Q.Pipe(['deviceready', 'stream'], function (params, subjects) {
			var calendar = params.deviceready[0];
			var onSuccess = params.deviceready[1];
			var onError = params.deviceready[2];
			var stream = subjects.stream;

			var title = stream.fields.title;
			var eventLocation = Q.getObject(["venue"], Places.Location.fromStream(stream));
			var interests = Calendars.Event.getInterests(stream);
			var notes = [];
			for (var i in interests) {
				notes.push(interests[i].title);
			}
			notes = notes.join();

			// start date seconds
			var startDate = parseInt(stream.getAttribute("startTime"));

			if (!startDate) {
				return console.warn("invalid event start time");
			}

			// end date if absent is startDate + 2 hours
			var endDate = parseInt(stream.getAttribute("endTime")) || startDate + 7200;

			// create data object from seconds
			startDate = new Date(startDate * 1000);
			endDate = new Date(endDate * 1000);

			if (action === "add") {
				// silently (on Android < 4 an interactive dialog is shown) add event to calendar
				calendar.createEvent(title, eventLocation, notes, startDate, endDate, function(){
					console.log("Event successfully added to calendar");
				}, onError);
			} else if (action === "delete") {
				calendar.deleteEvent(title, eventLocation, notes, startDate, endDate, function(){
					Q.handle(onComplete);
					console.log("Event successfully removed from calendar");
				}, onError);
			}
		});

		// wait for device ready
		Q.onReady.addOnce(function () {
			// try to get calendar plugin
			var calendar =Q.getObject(['plugins', 'calendar'], window)
				|| Q.getObject(['Calendars', 'Cordova'], Q);

			if (calendar && !calendar.createEvent && calendar.addEvent) {
				// Adapter: map new API to legacy API shape
				calendar.createEvent = function (title, location, notes, startDate, endDate, ok, err) {
					calendar.addEvent({
						title: title,
						location: location,
						notes: notes,
						startDate: startDate,
						endDate: endDate
					}, ok, err);
				};

				calendar.deleteEvent = function (title, location, notes, startDate, endDate, ok, err) {
					calendar.eventsInRange({
						startDate: startDate,
						endDate: endDate
					}, function (events) {
						var ev = events && events.find(function (e) {
							return e.title === title;
						});
						if (!ev) return ok && ok();
						calendar.deleteEvent(ev.id, ok, err);
					}, err);
				};
			}


			if (!calendar) {
				return console.warn("Calendar plugin not found!");
			}

			var onSuccess = function(message) { console.log("Success: " + JSON.stringify(message)); };
			var onError = function(message) { console.warn("Error: " + message); };

			if (action === "add") {
				// ask user to add event to native calendar
				Q.Text.get('Calendars/content', function (err, text) {
					text = Q.getObject(["event", "addToCalendar", "permissions"], text);

					if (!text) {
						return;
					}

					Q.confirm(text.prompt, function (res) {
						// regardless of the user's reply, we need to call
						// onComplete to avoid multiple questions. 
						// If user agreed, we will call onSuccess inside onComplete, 
						// and if not - just call onComplete without parameters.
						Q.handle(onComplete);

						if (!res){
							return;
						}

						pipe.fill('deviceready').apply(null, [calendar, onSuccess, onError]);
					}, {
						title: text.title,
						ok: text.yes,
						cancel: text.no
					});
				});

				return;
			}

			pipe.fill('deviceready').apply(null, [calendar, onSuccess, onError]);
		}, 'Calendars');

		// load event stream
		Q.Streams.get(publisherId, 'Calendars/event/' + eventId, pipe.fill('stream'));
	},
	/**
	 * add event to native calendar
	 * @method addToCalendar
	 * @static
	 * @param {String} publisherId Event stream publisher id
	 * @param {String} eventId Last part of event stream name (Calendars/event/[eventId])
	 */
	addToCalendar: function (publisherId, eventId) {
		this.handleCalendar(publisherId, eventId, "add");
	},
	/**
	 * remove event from native calendar
	 * @method removeFromCalendar
	 * @static
	 * @param {String} publisherId Event stream publisher id
	 * @param {String} eventId Last part of event stream name (Calendars/event/[eventId])
	 */
	removeFromCalendar: function (publisherId, eventId) {
		this.handleCalendar(publisherId, eventId, "delete");
	},
	/**
	 * Show a dialog letting the user choose how to add an event to their calendar.
	 * Presents buttons for Google Calendar, Outlook, and iCalendar (.ics download).
	 * @method addToCalendarDialog
	 * @static
	 * @param {String} publisherId Event stream publisher id
	 * @param {String} eventId Last part of event stream name (Calendars/event/[eventId])
	 * @param {Object} [options]
	 * @param {String} [options.title] Custom dialog title
	 * @param {String} [options.className] Extra CSS class(es) for the dialog
	 */
	addToCalendarDialog: function (publisherId, eventId, options) {
		options = options || {};
		var timeZone = Intl.DateTimeFormat().resolvedOptions().timeZone;
		var baseSrc = Q.url(publisherId + '/' + eventId);
		var qs = '?timeZone=' + encodeURIComponent(timeZone);

		Q.Text.get('Calendars/content', function (err, content) {
			var text = Q.getObject(['event', 'addToCalendar'], content) || {};
			var title = options.title
				|| Q.getObject(['dialog', 'title'], text)
				|| "Add Event to Calendar";

			var formats = [
				{ key: 'ics',     label: text.ics     || 'iCalendar' },
				{ key: 'gcal',    label: text.gcal    || 'Google' },
				{ key: 'outlook', label: text.outlook || 'Outlook' }
			];

			var $buttons = $('<div class="Calendars_addToCalendar_buttons" />');

			Q.each(formats, function (i, format) {
				var src = baseSrc + '/add.' + format.key + qs;
				$('<a />')
					.attr({
						'href': '#addToCalendar_' + format.key,
						'id': 'Calendars_addToCalendar_' + format.key
					})
					.addClass('Calendars_addToCalendar_button')
					.css({'display': 'inline-block', 'vertical-align': 'middle'})
					.append(
						$('<img />').attr({
							alt: format.label,
							src: Q.url('{{Calendars}}/img/formats/' + format.key + '.png')
						}),
						$('<div />').text(format.label)
					)
					.on(Q.Pointer.fastclick, function () {
						if (format.key === 'ics') {
							// download .ics via hidden iframe
							var iframe = document.createElement('iframe');
							iframe.setAttribute('src', src);
							iframe.setAttribute('style', 'display: none;');
							Q.addEventListener(iframe, 'load', function () {
								Q.removeElement(iframe);
							});
							document.body.appendChild(iframe);
							if (Q.info.platform !== 'ios') {
								window.open(src, '_blank');
							}
						} else {
							// gcal and outlook open directly
							window.open(src, '_blank');
						}
						Q.Dialogs.pop();
						var path = ['addToCalendar', 'added', publisherId, eventId];
						Q.Cache.local('Calendars').set(path, true);
						return false;
					})
					.appendTo($buttons);
			});

			Q.Dialogs.push({
				emoji: '📅',
				title: title,
				content: $('<div class="Calendars_addToCalendar_content" />')
					.append($buttons),
				elementId: 'Calendars_addToCalendar_dialog',
				className: 'Calendars_addToCalendar_dialog '
					+ (options.className || ''),
				onClose: function () {
					$(this).remove();
				}
			});
		});
	},
	/**
	 * Show a dialog listing everyone participating in an event,
	 * grouped by "going" and sorted by first name, then last name.
	 * The server only serves the data to event admins and screeners.
	 * @method attendanceDialog
	 * @static
	 * @param {String} publisherId Event stream publisher id
	 * @param {String} eventId Last part of event stream name (Calendars/event/[eventId])
	 * @param {Object} [options]
	 * @param {String} [options.title] Custom dialog title
	 * @param {String} [options.className] Extra CSS class(es) for the dialog
	 * @param {Function} [options.onSelect] Called with (userId, person, element)
	 */
	attendanceDialog: function (publisherId, eventId, options) {
		options = options || {};

		Q.Text.get('Calendars/content', function (err, content) {
			var text = Q.getObject(['attendance'], content) || {};

			Q.Dialogs.push({
				emoji: options.emoji || '🙋',
				title: options.title || text.Title || "Attendance",
				className: 'Calendars_attendance_dialog '
					+ (options.className || ''),
				content: $('<div />').tool('Calendars/attendance', {
					publisherId: publisherId,
					eventId: eventId,
					onSelect: options.onSelect || new Q.Event()
				}),
				destroyOnClose: true
			});
		});
	},
	onUpdateParticipants: new Q.Event(),
	/**
	 * Find Streams/participants tool inside tool and update avatars with badges
	 * @method updateParticipants
	 * @static
	 * @param {object} params
	 * @param {String} params.participant Streams_Participant object
	 * @param {Q.Tool} params.avatar Users/avatar tool need to update
	 * @param {String|Object} params.type string or array of strings
	 */
	updateParticipants: function(params){
		params = params || {};

		if (Q.handle(this.onUpdateParticipants, null, [params]) === false) {
			return;
		}

		if (Q.isEmpty(Q.getObject("type", params))) {
			return;
		}

		var avatarTool = params.avatar;
		if (!avatarTool) {
			return console.warn('Calendars.Event.updateParticipants: avatar undefined');
		}

		var participant = params.participant;
		if (!participant) {
			return console.warn('Calendars.Event.updateParticipants: participant undefined');
		}

		var $avatarToolElement = $(avatarTool.element);
		var size = "16px";
		var bottom = "15px";
		if (Q.getObject("state.icon", avatarTool) >= 80) {
			size = "32px";
			bottom = "25px";
		}

		var qBadgeTool = Q.Tool.from(avatarTool.element, "Q/badge");
		var qBadgeParams = {};

		var types = typeof params.type === 'string' ? [params.type] : params.type;
		for (var type of types) {
			switch (type) {
				case 'attendee':
					qBadgeParams.br = {
						size,
						bottom,
						right: "0px",
						display: "block",
						className: "Calendars_event_attendee",
						content: '<i class="qp-calendars-checkmark"></i>'
					};
					break;
				case 'arrived':
					qBadgeParams.br = {
						size,
						bottom,
						right: "0px",
						display: "block",
						className: "Calendars_event_arrived",
						content: '<i class="qp-calendars-checkmark"></i>'
					};
					break;
				case 'rejected':
				case 'requested':
				case 'registered':
					$avatarToolElement.attr({"data-role": type});
					break;
				case 'paid-no':
				case 'paid-reserved':
				case 'paid-fully':
					$avatarToolElement.attr({"data-paid": type.split('-').pop()});
					break;
				case 'staff':
					qBadgeParams.tr = {
						size,
						top: "0px",
						right: "0px",
						display: "block",
						className: "Calendars_event_staff",
						content: '<i class="qp-communities-owner"></i>'
					}
					break;
				case 'speaker':
					qBadgeParams.tr = {
						size,
						top: "0px",
						right: "0px",
						display: "block",
						className: "Calendars_event_speaker",
						content: '<i class="qp-calendars-mic"></i>'
					};
					break;
				case 'leader':
				case 'host':
					qBadgeParams.tr = {
						size,
						top: "0px",
						right: "0px",
						display: "block",
						className: "Calendars_event_" + type,
						content: '<i class="qp-calendars-mic"></i>'
					};
					break;
				default:
					// maybe someone else will handle it
					break;
			}
		}

		if (Q.isEmpty(qBadgeParams)) {
			return;
		}

		if (!qBadgeTool) {
			return $avatarToolElement.tool('Q/badge', qBadgeParams).activate();
		}

		// delete badges for defined corners of existent Q/badge tool
		Q.each(['tl', 'tr', 'br', 'bl'], function(i, corner){
			if (qBadgeParams[corner]) {
				qBadgeTool.state[corner] = null;
				qBadgeTool.refresh();
			}
		});
		// update Q/badge tool state with new corners and refresh tool
		Q.extend(qBadgeTool.state, 10, qBadgeParams);
		qBadgeTool.refresh();
	},
	/**
	 * Compute the badge types for a participant, the same way the event tool
	 * does. Pure — no DOM side effects — so other tools (such as
	 * Calendars/attendance) can render identical badges.
	 * @method participantTypes
	 * @static
	 * @param {Streams_Participant} participant
	 * @param {Object} [options]
	 * @param {Boolean} [options.paymentRequired] whether the event requires payment
	 * @return {Array} pass this as the "type" of updateParticipants
	 */
	participantTypes: function (participant, options) {
		var type = [];
		var k;

		var leaderRoles = ['leader', 'host', 'speaker', 'staff'];
		for (k = 0; k < leaderRoles.length; k++) {
			if (participant.testRoles(leaderRoles[k])) {
				type.push(leaderRoles[k]);
				break;
			}
		}

		var attendeeRoles = ['attendee', 'arrived'];
		for (k = 0; k < attendeeRoles.length; k++) {
			if (participant.testRoles(attendeeRoles[k])) {
				type.push(attendeeRoles[k]);
				break;
			}
		}

		var statusRoles = ['rejected', 'requested', 'registered'];
		for (k = 0; k < statusRoles.length; k++) {
			if (participant.testRoles(statusRoles[k])) {
				type.push(statusRoles[k]);
				break;
			}
		}

		if (Q.getObject("paymentRequired", options)) {
			switch (participant.getExtra('paid')) {
				case 'reserved': type.push('paid-reserved'); break;
				case 'fully':    type.push('paid-fully');    break;
				default:         type.push('paid-no');
			}
		}

		return type;
	},
	/**
	 * Get interests from event (for back compatibility)
	 * @method getInterests
	 * @static
	 * @param {Streams_Stream} eventStream
	 */
	getInterests: function(eventStream){
		return JSON.parse(eventStream.fields.interests || null) || eventStream.getAttribute('interests');
	},
	/**
	 * Begin scanning QR codes and checking people in
	 * @method scanEventCheckinQRCodes
	 * @static
	 * @param {Streams_Stream} stream Event stream, for which participants will be
	 * @param {function} [onAvatarScanned] callback called after scanned avatar activated. Pass avatar tool as context.
	 *  marked "checked in" with participant.setExtra("checkin", true)
	 */
	scanEventCheckinQRCodes: function (stream, onAvatarScanned, eventTool) {
		// called as Calendars.Event.scanEventCheckinQRCodes(...), so "this" is
		// the static object, not a tool — take the tool explicitly, and only
		// fall back to "this" when it actually looks like a tool.
		eventTool = eventTool
			|| (this && this.element ? this : null);

		// need to add/remove Q_working. Scoped to the tool when we have one,
		// otherwise we'd grab the button of every event tool on the page.
		var $button = eventTool
			? $(".Calendars_aspect_checkin", eventTool.element)
			: $();

		// the camera decodes the same code many times a second, so remember
		// who we just sent and don't hammer the server (or stack up alerts)
		var lastUserId = null;

		function _clearScannedAvatar() {
			$(".Calendars_event_scanning_avatar").each(function () {
				// remove the tool too, not just the element
				Q.Tool.remove(this, true, true);
			});
		}

		// make this button inactive
		$button.addClass("Q_working");

		// on scanner close - remove Q_working. Keyed, so repeated scanning
		// sessions replace this handler instead of piling up.
		Q.Camera.Scan.onClose.set(function () {
			_clearScannedAvatar();
			lastUserId = null;
			$button.removeClass("Q_working");
			Q.Camera.Scan.onClose.remove('Calendars.checkin');
		}, 'Calendars.checkin');

		// run QR scanner
		Q.Camera.Scan.animatedQR(function _request(fields) {
			// url must have the fields: "u", "e", "s"
			// for "user", "expires", "signature"
			// also has optional fields: "join"
			// todo: check s and e and if they are invalid, ask user
			// to regenerate QR code on their "me" page

			// same person still in frame — ignore. A "join" retry is a
			// deliberate second call, so let that one through.
			if (fields.u && fields.u === lastUserId && !fields.join) {
				return;
			}
			lastUserId = fields.u;

			Q.req('Calendars/checkin',
				['participating', 'message'],
				function (err, result) {
					var fem = Q.firstErrorMessage(err, result);
					if (fem) {
						lastUserId = null; // let them try again
						return Q.alert("Error: " + fem);
					}

					var slots = Q.getObject('slots', result) || {};
					// this used to read "participated", which the server never
					// sets, so the check always passed and the join branch
					// below was unreachable. The slot is "participating".
					var participating = slots.participating;

					// if user is participating - that's all fine, just exit
					if (participating !== false) {
						var message = slots.message;
						if (message) {
							Q.alert(message);
						}

						// no need to mark them here: Calendars/checkin already
						// granted "attendee" (or "arrived" when the event needs
						// payment they haven't made)

						// stop showing previous avatar
						_clearScannedAvatar();

						// show users avatar above video element
						var avatar = $('<div />')
							.addClass("Calendars_event_scanning_avatar")
							.tool('Users/avatar', {userId: fields.u, icon: '80'});

						// instascan
						if (typeof QRScanner === "undefined") {
							avatar.insertAfter(".Q_scanning video");
						} else { // cordova QRScanner plugin
							$("body").append(avatar);
						}
						avatar.activate(function () {
							Q.handle(onAvatarScanned, this);
						});
						return;
					}

					// if user wasn't participating, ask whether to make them join the stream
					Q.Text.get('Calendars/content', function (err, text) {
						var question = slots.message;
						Q.confirm(question, function (res) {
							if (!res){
								lastUserId = null;
								return;
							}
							// set new param "join", now user will join and checkin
							fields.join = true;

							// and execute this request again with this param
							_request(fields);
						}, {
							ok: text.QRScanner.confirmYes,
							cancel: text.QRScanner.confirmNo
						});
					});
				}, {
					method: 'post',
					fields: Q.extend({
						userId: fields.u,
						expires: fields.e,
						sig: fields.s,
						join: fields.join
					}, {
						publisherId: stream.fields.publisherId,
						streamName: stream.fields.name
					})
				});
		}, null, {
			instascan: {
				mode: "scanQR"
			}
		});
	},
	/**
	 * Check a participant in to an event from the attendance sheet, or undo it.
	 *
	 * The server writes the same roles Calendars/checkin does: "attendee"
	 * when they're checked in, or "arrived" when the event requires payment,
	 * they haven't paid, and the caller isn't an admin who can approve it.
	 * Only event admins and screeners are allowed to call this.
	 *
	 * @method setAttending
	 * @static
	 * @param {String} publisherId Event stream publisher id
	 * @param {String} eventId Last part of event stream name
	 * @param {String} userId Whose participation to mark
	 * @param {Boolean} attending
	 * @param {Function} [callback] Called with (err, participantFields)
	 */
	setAttending: function (publisherId, eventId, userId, attending, callback) {
		Q.req('Calendars/attending', ['participant', 'attending'],
			function (err, response) {
				var msg = Q.firstErrorMessage(err, response && response.errors);
				if (msg) {
					console.warn("Calendars.Event.setAttending: " + msg);
					return Q.handle(callback, null, [msg]);
				}
				Q.handle(callback, null, [
					null,
					Q.getObject(['slots', 'participant'], response),
					Q.getObject(['slots', 'attending'], response)
				]);
			}, {
				method: 'post',
				fields: {
					publisherId: publisherId,
					eventId: eventId,
					userId: userId,
					attending: attending ? 1 : 0
				}
			});
	},
	onStarted: new Q.Event.factory(null, ["", ""]),
	onEnded: new Q.Event.factory(null, ["", ""])
};
Q.Streams.define('Calendars/event', function (fields) {
	var eventStream = this;

	// include extended fields to stream
	if (fields) {
		for (var k in fields) {
			if (k in eventStream.fields) {
				continue;
			}

			eventStream.fields[k] = Q.copy(fields[k]);
		}
	}

	eventStream.onStarted = Calendars.Event.onStarted(
		eventStream.fields.publisherId, eventStream.fields.name
	);
	eventStream.onEnded = Calendars.Event.onEnded(
		eventStream.fields.publisherId, eventStream.fields.name
	);

	var startTime = (parseInt(this.getAttribute('startTime')) || 0) * 1000;
	var endTime = (parseInt(this.getAttribute('endTime')) || 0) * 1000;
	var timeToStart = startTime - Date.now();
	var timeToEnd = endTime - Date.now();

	if (timeToStart > 0) {
		setTimeout(function () {
			Q.handle(eventStream.onStarted, this);
		}, timeToStart);
	} else {
		Q.handle(eventStream.onStarted, this);
	}

	if (timeToEnd > 0) {
		setTimeout(function () {
			Q.handle(eventStream.onEnded, this);
		}, timeToEnd);
	} else {
		Q.handle(eventStream.onEnded, this);
	}
});

Calendars.Recurring = {
	/**
	 * Send request to change participant extra of current user
	 * @method setRecurring
	 * @static
	 * @param {Streams.Stream} stream
	 * @param {Object} recurring Contain info recurring info
	 * @param {String} [recurring.action="settings"] Can be "settings" - update just user participant, and "admin" - update whole recurring category.
	 * @param {String} [recurring.period]
	 * @param {String} [recurring.days] Array of recurring days (["Mon", "Tue", ...])
	 * @param {String} [recurring.relatedParticipants] Array of related participants in format [{publisherId: ..., streamName: ...}]. Thes streams will be related to future recurring streams.
	 * @param {Function} [callback]
	 */
	setRecurring: function (stream, recurring, callback) {
		// if relatedParticipants defined as empty array, pass to server string "empty" because we can't send empty array
		if (Q.isArrayLike(recurring.relatedParticipants) && Q.isEmpty(recurring.relatedParticipants)) {
			recurring.relatedParticipants = "empty";
		}

		// same with days
		if (Q.isArrayLike(recurring.days) && Q.isEmpty(recurring.days)) {
			recurring.days = "empty";
		}

		Q.req('Calendars/recurring', ['participant'], function (err, data) {
			var msg = Q.firstErrorMessage(
				err, data && data.errors
			);
			if (msg) {
				Q.handle(callback, null, [msg]);
				return console.warn(msg);
			}

			Q.handle(callback);
		}, {
			method: 'put',
			fields: {
				publisherId: stream.fields.publisherId,
				streamName: stream.fields.name,
				action: recurring.action || "settings",
				recurringInfo: {
					period : recurring.period || null,
					days: JSON.stringify(recurring.days || null),
					startDate: recurring.startDate,
					endDate: recurring.endDate,
					relatedParticipants: JSON.stringify(recurring.relatedParticipants || null)
				}
			}
		});
	},
	/**
	 * Get recurring category stream
	 * @method getRecurringCategory
	 * @static
	 * @param {Streams.Stream} stream
	 * @param {Function} callback
	 */
	getRecurringCategory: function (stream, callback) {
		if(!stream) {
			return;
		}

		Q.Streams.related.force(stream.fields.publisherId, stream.fields.name, "Calendars/recurring", false, {
			withParticipant: false,
			limit: 1
		}, function (err, response) {
			var msg = Q.firstErrorMessage(err, response && response.errors, this && this.errors);
			if (msg) {
				console.warn("Calendars.getRecurringData: " + msg);
				return false;
			}

			var related = this;

			// get first related stream
			for (var first in related.relatedStreams) {  break; }
			var recurringStream = first && related.relatedStreams[first];

			// execute callback with stream as context
			Q.handle(callback, recurringStream);
		});
	},
	/**
	 * Get availability category stream
	 * @method getAvailabilityCategory
	 * @static
	 * @param {Streams.Stream} stream
	 * @param {Function} callback
	 */
	getAvailabilityCategory: function (stream, callback) {
		if(!stream) {
			return;
		}

		Q.Streams.related.force(stream.fields.publisherId, stream.fields.name, "Calendars/event", false, {
			prefix: "Calendars/availability/",
			withParticipant: false,
			limit: 1
		}, function (err, response) {
			var msg = Q.firstErrorMessage(err, response && response.errors, this && this.errors);
			if (msg) {
				console.warn("Calendars.getRecurringData: " + msg);
				return false;
			}

			var related = this;

			// get first related stream
			for (var first in related.relatedStreams) {  break; }
			var availabilityStream = first && related.relatedStreams[first];

			// execute callback with stream as context
			Q.handle(callback, availabilityStream);
		});
	},
	/**
	 * Get participant extra of current user
	 * @method getRecurringData
	 * @static
	 * @param {Streams.Stream} stream
	 * @param {Function} callback
	 */
	getRecurringData: function (stream, callback) {
		Calendars.Recurring.getRecurringCategory(stream, function(){
			if (!Q.Streams.isStream(this)) {
				return;
			}

			var recurringStream = this;
			var data = {};
			data.eventRecurring = recurringStream.getAllAttributes();

			Q.Streams.Participant.get.force(
				recurringStream.fields.publisherId,
				recurringStream.fields.name,
				Q.Users.loggedInUser.id,
				function (err, participant) {
					var msg = Q.firstErrorMessage(err);
					if (msg) {
						console.warn("Calendars.getRecurringData: " + msg);
						return;
					}

					data.userRecurring = participant && participant.getAllExtras() || {};

					Q.handle(callback, recurringStream, [data]);
				}
			);
		});
	},
	/**
	 * Open dialog with calendar to select days.
	 * @method dialog
	 * @static
	 * @param {String} options.period "weekly" or "monthly"
	 * @param {Array} options.days Array of days (['Sun', 'Mon', ...] or [1, 2, ...])
	 * @param {String} options.action Can be "settings" (edit mode) or "view".
	 * @param {Function} options.callback Callback execute after dialog close
	 * @param {Array} options.possibleDays Array with possible to select days. If empty - all days possible.
	 * @param {boolean} options.justonce Whether to show the "just once" option
	 * @param {Array} options.possibleTimeSlots Array with possible time slots. If empty - whole day selected.
	 * @param {Array} options.timeSlots Array with time slots selected by default.
	 */
	dialog: function (options) {
		var fields = Q.extend({}, Calendars.Recurring.dialog.options, options);
		var action = options.action || 'settings';
		var recurringState = fields.justonce ? "justonce" : "recurring";
		var searchForArray = function (haystack, needle) {
			if (!Q.isArrayLike(haystack) || !Q.isArrayLike(needle)) {
				return false;
			}

			var i, j, current;
			for(i = 0; i < haystack.length; ++i){
				if(needle.length === haystack[i].length){
					current = haystack[i];
					for(j = 0; j < needle.length && needle[j] === current[j]; ++j);
					if(j === needle.length)
						return i;
				}
			}
			return false;
		}

		var pipe = new Q.Pipe(["pickadateStyle", "pickadateScripts", "text"], function (params) {
			var text = params.text[0];
			var dialogText = text.recurring.dialog;
			var $dialog = null;
			var $startDate = $("<input placeholder='" + dialogText.startDate + "' value='" + (options.startDate || "") + "'>");
			var $endDate = $("<input placeholder='" + dialogText.endDate + "' value='" + (options.endDate || "") + "'>");

			Q.Dialogs.push({
				emoji: '🔁',
				title: text.event.composer.RecurringTitle,
				className: 'Calendars_recurring_dialog Calendars_recurring_dialog_' + action,
				apply: action !== 'view',
				content: (function(){
					$startDate.add($endDate).pickadate({
						showMonthsShort: true,
						format: 'mmm d, yyyy',
						formatSubmit: 'yyyy/mm/dd',
						hiddenName: true,
						min: new Date(),
						container: 'body',
						onOpen: function () {
							this.$root.css("z-index", parseInt($dialog.css("z-index") || 1) + 1);
						}
					});

					var $controls = $("<div class='Calendars_recurring_dialog_controls'>");
					var $justonce = $("<div data-value='justonce'>")
						.html(dialogText.justOnce)
						.appendTo($controls);
					var	$recurring = $("<div data-value='recurring'>")
						.html(dialogText.recurring)
						.appendTo($controls);

					if (!Q.isEmpty(fields.possibleDays) && !Q.isEmpty(fields.days)) {
						recurringState = "recurring";
						$recurring.addClass("Q_selected");
					} else {
						recurringState = "justonce";
						$justonce.addClass("Q_selected");
					}

					var $daysBox = $("<div class='Calendars_recurring_dialog_days'>");
					if (fields.period === "weekly") {
						Q.each(text.weekdaysLong, function (weekDay, weekDayLong) {
							var $day = $("<div>").attr("data-day", weekDay).html("<div class='Calendars_recurring_dialog_dayName'>" + weekDayLong + "</div>");
							$day.on(Q.Pointer.fastclick, function () {
								if (!$day.hasClass("Q_disabled")) {
									$day.toggleClass('Q_selected');
								}

								return false;
							});

							var classes = [];
							if(fields.possibleDays && !fields.possibleDays[weekDay]){
								classes.push('Q_disabled');
							} else if(fields.days && fields.days[weekDay]) {
								classes.push('Q_selected');
							}

							// for enabled days collect time slots (if exists)
							if (!classes.includes("Q_disabled")) {
								Q.each(fields.possibleDays[weekDay], function (i, possibleTimeSlot) {
									// disable $day click event because now it controls from timeSlots
									$day.off(Q.Pointer.fastclick);

									var $timeSlot = $("<div>").attr("data-timeSlot", possibleTimeSlot).html(possibleTimeSlot.join(" - "));
									$timeSlot.on(Q.Pointer.fastclick, function () {
										if ($timeSlot.hasClass("Q_selected")) {
											$timeSlot.removeClass("Q_selected");
											if (!$("[data-timeSlot].Q_selected", $day).length) {
												$day.removeClass("Q_selected");
											}
										} else {
											$timeSlot.addClass("Q_selected");
											$day.addClass("Q_selected");
										}
									});

									var classes = [];
									if (searchForArray(fields.days[weekDay], possibleTimeSlot) !== false) {
										classes.push('Q_selected');
									}

									$timeSlot.attr("class", classes.join(' '));
									$day.append($timeSlot);
								});
							}

							$day.attr("class", classes.join(' '));

							$daysBox.append($day);

						});
					}

					return $controls.add($startDate).add($endDate).add($daysBox);
				})(),
				destroyOnClose: true,
				onActivate: function (dialog) {
					$dialog = $(dialog);
					$dialog.attr("data-recurringState", recurringState);

					// controls click event
					$(".Calendars_recurring_dialog_controls > div", dialog).on(Q.Pointer.fastclick, function () {
						var $this = $(this);
						var value = $this.attr("data-value");

						$this.addClass("Q_selected").siblings().removeClass("Q_selected");

						if (value === "justonce") {
							recurringState = "justonce";
						} else {
							recurringState = "recurring";
						}
						$dialog.attr("data-recurringState", recurringState);
					});
				},
				onClose: function (dialog) {
					if (action === "view") {
						return;
					}

					var days = {};

					if (recurringState === "recurring") {
						$(".Q_selected[data-day]", dialog).each(function () {
							var $day = $(this);
							var day = $day.attr('data-day');
							days[day] = [];

							$(".Q_selected[data-timeSlot]", $day).each(function () {
								days[day].push($(this).attr('data-timeslot').split(","));
							});
						});
					}

					var startDate = $startDate.pickadate().pickadate("picker").get();
					var endDate = $endDate.pickadate().pickadate("picker").get();
					Q.handle(options.callback, days, [days, startDate, endDate]);
				}
			});
		});

		Q.addStylesheet([
			'{{Q}}/pickadate/themes/default.css',
			'{{Q}}/pickadate/themes/default.date.css'
		], pipe.fill("pickadateStyle"));
		Q.addScript([
			'{{Q}}/pickadate/picker.js',
			'{{Q}}/pickadate/picker.date.js'
		], pipe.fill("pickadateScripts"));
		Q.Text.get('Calendars/content', function (err, text) {
			pipe.fill("text")(text);
		});
	}
};

Q.Text.get('Calendars/content', function (err, text) {
	Q.text.Calendars = text;
});

Calendars.Recurring.dialog.options = {
	period: "weekly",
	days: [],
	possibleDays: [],
	possibleTimeSlots: [],
	timeSlots: [],
	justonce: true
};

Calendars.Payment = {

};

Q.Streams.Tool.highlightPreviews('Calendars/event');

// listen for Calendars/payment/skip message to show notice that user no need to pay
Q.Streams.onMessage('', 'Calendars/payment/skip')
.set(function (message) {
	// skip messages older than 24 hours
	var timeDiff = Math.abs((new Date(message.sentTime).getTime() - new Date().getTime()))/1000;
	if (timeDiff >= parseInt(Q.Streams.notifications.notices.expired)) {
		return;
	}

	var reason = message.getInstruction('reason');

	Q.Text.get('Calendars/content', function (err, text) {
		var content = text.event.tool[reason === "publisher" ? "PublisherDontPay" : "AdminDontPay"];
		Q.Notices.add({
			content: content,
			timeout: 5
		});
	});
}, 'Calendars.notifications.notice');

	
// show Q.Notice when somebody opened webrtc in chat where current user participated
Q.Streams.onMessage('', 'Media/livestream/started')
.set(function (message) {
	console.log('Media/livestream/started', message, arguments);
	var instructions = JSON.parse(message.instructions);
	var livestreamStreamName = instructions.streamName;
	var livestreamStreamPublisherId = instructions.publisherId;
	var eventStreamName = message.streamName;
	var eventStreamPublisherId = message.publisherId;

	if (message.byUserId === Q.Users.loggedInUserId()) {
		return;
	}

	// skip messages older than 24 hours
	var timeDiff = Math.abs((new Date(message.sentTime).getTime() - new Date().getTime())) / 1000;
	if (timeDiff >= parseInt(Q.Streams.notifications.notices.expired)) {
		return;
	}

	showLivestreamNotice(livestreamStreamPublisherId, livestreamStreamName, eventStreamPublisherId, eventStreamName);

}, "Calendars.events.livestream");


function showLivestreamNotice(livestreamPublisherId, livestreamStreamName, eventStreamPublisherId, eventStreamStreamName) {

	Q.Text.get("Calendars/content", function (err, text) {

		text = Q.getObject(["notifications", "livestream"], text);
		//var text = Q.Text.collection[Q.Text.language]['Calendars/content'];

		Q.Streams.get.force(eventStreamPublisherId, eventStreamStreamName, function () {
			let eventStream = this;
			console.log('notice eventStream', eventStream)

			// return if user doesn't subscribed to stream
			if (Q.getObject("participant.subscribed", this) !== 'yes') {
				return;
			}

			Q.Streams.get.force(livestreamPublisherId, livestreamStreamName, function () {
				let livestreamStream = this;
				console.log('notice livestreamStream', livestreamStream)

				Q.Streams.Avatar.get(livestreamPublisherId).then(function (avatar) {
					let name = avatar.displayName();
					let iconUrl = avatar.iconUrl();

					let container = document.createElement('DIV');
					container.className = 'Calendars_livestream_notice';

					let avatarContainer = document.createElement('DIV');
					avatarContainer.className = 'Calendars_livestream_notice_avatar';
					container.appendChild(avatarContainer);
					let avatarImg = document.createElement('IMG');
					avatarImg.src = iconUrl;
					avatarContainer.appendChild(avatarImg);


					let descriptionContainer = document.createElement('DIV');
					descriptionContainer.className = 'Calendars_livestream_notice_desc';
					container.appendChild(descriptionContainer);

					let descriptionText = document.createElement('SPAN');
					descriptionText.className = 'Calendars_livestream_notice_text';
					descriptionText.innerHTML = text.StartedByUser.interpolate({ user: name, event: eventStream.fields.title });
					descriptionContainer.appendChild(descriptionText);


					let buttonContainer = document.createElement('DIV');
					buttonContainer.className = 'Calendars_livestream_notice_buttons';
					container.appendChild(buttonContainer);
					let watchButton = document.createElement('BUTTON');
					watchButton.className = 'Q_button Calendars_livestream_notice_join';
					watchButton.innerHTML = text.JoinAudience;
					buttonContainer.appendChild(watchButton);

					let closeButton = document.createElement('SPAN');
					closeButton.className = 'Calendars_livestream_notice_close';
					closeButton.innerHTML = text.Close;
					buttonContainer.appendChild(closeButton);

					let noticeKey = 'livestreamStarted_' + livestreamStream.fields.name + '_' + (new Date())
					Q.Notices.add({
						closeable: false,
						key: noticeKey,
						type: 'online-event',
						timeout: 10,
						content: container.outerHTML
					});

					let noticeEl = Q.Notices.get(noticeKey)
					if (noticeEl) {
						noticeEl.onclick = null;
						let watchButton = noticeEl.querySelector('.Calendars_livestream_notice_join');
						let closeButton = noticeEl.querySelector('.Calendars_livestream_notice_close');

						['click', 'auxclick'].forEach(function (eventName) {
							watchButton.addEventListener(eventName, function (e) {
								openLivestreamTool(e, livestreamStream.fields.publisherId, livestreamStream.fields.name, livestreamStream.url());
								Q.Notices.remove(noticeKey);
							})
						})

						closeButton.addEventListener('click', function (e) {
							Q.Notices.remove(noticeKey);
						})
					}
				})
			})



		}, {
			withParticipant: true,
			withSubscriptionRules: true
		});

	});


	function openLivestreamTool(e, publisherId, streamName, url) {
		console.log('openLivestreamTool e.button', e.button)
		if (e.ctrlKey || e.button === 1) {
			window.open(url, "_blank");
			return;
		};

		if (Q.Media) {
			Q.Media.openLivestreamTool(publisherId, streamName)
		}
	}
}

	


Q.Text.addFor(
	['Q.Tool.define', 'Q.Template.set'],
	'Calendars/', ["Calendars/content"]
);
Q.Tool.define({
	"Calendars/event/edit": {
		js: "{{Calendars}}/js/tools/event/edit.js"
	},
	"Calendars/event/extensions": {
		js: "{{Calendars}}/js/tools/event/extensions.js"
	},
	"Calendars/event": {
		js: "{{Calendars}}/js/tools/event.js",
		css: "{{Calendars}}/css/event.css"
	},
	"Calendars/event/preview": {
		js: "{{Calendars}}/js/tools/event/preview.js",
		css: "{{Calendars}}/css/eventPreview.css",
		placeholder: {
			html: "<div style='position: relative; height: 200px' class='Q_placeholder_shimmer'><div style='position: absolute; top: 10px; left: 10px; width: 70%; height: 20px;'></div><div style='position: absolute; top: 50px; left: 10px; width: 50%; height: 20px;'></div></div>"
		}
	},
	"Calendars/event/composer": {
		js: "{{Calendars}}/js/tools/event/composer.js",
		css: [
			'{{Calendars}}/css/composer.css',
			'{{Q}}/pickadate/themes/default.css',
			'{{Q}}/pickadate/themes/default.date.css'
		]
	},
	"Calendars/attendance": {
		js: "{{Calendars}}/js/tools/attendance.js",
		css: "{{Calendars}}/css/attendance.css"
	},
	"Calendars/follow": {
		js: "{{Calendars}}/js/tools/follow.js",
		css: "{{Calendars}}/css/follow.css"
	},
	"Calendars/provider": {
		js: "{{Calendars}}/js/tools/provider.js",
		css: ["{{Calendars}}/css/directory.css", "{{Calendars}}/css/provider.css"]
	},
	"Calendars/provider/edit": {
		js: "{{Calendars}}/js/tools/provider/edit.js",
		css: "{{Calendars}}/css/provider.css"
	},
	"Calendars/directory": {
		js: "{{Calendars}}/js/tools/directory.js",
		css: "{{Calendars}}/css/directory.css"
	},
	"Calendars/alerts": {
		js: "{{Calendars}}/js/tools/alerts.js",
		css: "{{Calendars}}/css/alerts.css"
	},
	"Calendars/deal": {
		js: "{{Calendars}}/js/tools/deal.js",
		css: "{{Calendars}}/css/deal.css"
	},
	"Calendars/waitlist": {
		js: "{{Calendars}}/js/tools/waitlist.js",
		css: "{{Calendars}}/css/waitlist.css"
	},
	"Calendars/join": {
		js: "{{Calendars}}/js/tools/join.js",
		css: "{{Calendars}}/css/join.css"
	},
	"Calendars/program": {
		js: "{{Calendars}}/js/tools/program.js",
		css: "{{Calendars}}/css/program.css"
	},
	"Calendars/presence": {
		js: "{{Calendars}}/js/tools/presence.js",
		css: "{{Calendars}}/css/presence.css"
	},
	"Calendars/relatedParticipants": {
		js: "{{Calendars}}/js/tools/relatedParticipants.js",
		css: "{{Calendars}}/css/relatedParticipants.css"
	},
	"Calendars/relatedParticipantLabels": {
		js: "{{Calendars}}/js/tools/relatedParticipantLabels.js",
		css: "{{Calendars}}/css/relatedParticipants.css"
	},
	"Calendars/recurring": "{{Calendars}}/js/tools/recurring.js",
	"Calendars/payment": "{{Calendars}}/js/tools/payment.js",
	"Calendars/timeslots": "{{Calendars}}/js/tools/timeslots.js",
	"Calendars/import": {
		js: "{{Calendars}}/js/tools/import.js",
		css: "{{Calendars}}/css/import.css"
	},
	"Calendars/availabilities": "{{Calendars}}/js/tools/availabilities.js",
	"Calendars/service/browser": "{{Calendars}}/js/tools/service/browser.js",
	"Calendars/availability/preview": "{{Calendars}}/js/tools/availability/preview.js",
	"Calendars/ics/subscribe": "{{Calendars}}/js/tools/ics/subscribe.js"
});

Q.Template.set('Calendars/templates/event/tool', undefined, {
	type: 'handlebars',
	text: ['Calendars/content']
});

// NOTE: We are inserting arbitrary HTML from user names,
// but it's escaped by avatar.prototype.displayName()
Q.Template.set('Calendars/event/hosts/avatar/contents', 
	'<{{tag}} class="Users_avatar_name Calendars_event_hosted">'
		+ '<span class="Calendars_event_hostedBy">'
			+ '{{{interpolate event.tool.HostedBy name=name}}}'
		+ '</span>'
	+ '</{{tag}}>',
	{
		type: 'handlebars',
		text: ['Calendars/content']
	}
);
Q.Template.set('Calendars/event/hosts/avatar/contents', 
	'<{{tag}} class="Users_avatar_name Calendars_event_hosted">'
		+ '<span class="Calendars_event_hostedBy">'
			+ '{{{interpolate event.tool.HostedBy name=name}}}'
		+ '</span>'
	+ '</{{tag}}>',
	{
		type: 'handlebars',
		text: ['Calendars/content']
	}
);

})(Q, Q.jQuery);
