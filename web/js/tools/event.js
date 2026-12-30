/**
 * Calendars/event tool.
 * Renders interface for an event — going, participants, payment,
 * time, location, interests, and admin controls.
 *
 * Media concerns (teleconference, livestream) are delegated to
 * child tools in the Media plugin: Media/webrtc/event and
 * Media/livestream/event.
 *
 * @module Calendars-event
 * @class Calendars/event
 */
(function (Q, $, window, undefined) {

var Users = Q.Users;
var Streams = Q.Streams;
var Calendars = Q.Calendars;
var Places = Q.Places;

// Says how many rides are offered to and from the event
function _ridesNote(tool, stream) {
	Q.req('Travel/offers', 'data', function (err, response) {
		var data = Q.getObject('slots.data', response);
		if (!data || !data.count) {
			return;
		}
		Q.Travel.offersText(function (content, offers) {
			var $where = tool.$('.Q_aspect_where');
			if (!$where.length || tool.$('.Calendars_rides_note').length) {
				return;
			}
			var text = offers[data.details ? 'Count' : 'OnlyGoing'];
			$("<div class='Calendars_rides_note'>")
				.text('🚗 ' + text.interpolate({count: data.count}))
				.insertBefore($where);
		});
	}, {
		method: 'get',
		fields: {
			publisherId: stream.fields.publisherId,
			streamName: stream.fields.name
		}
	});
}

// A search for parking around the event, for the hours it runs, in the
// venue's own time. SpotHero covers North America.
function _parkingUrl(stream, location, startTime, endTime) {
	var lat = parseFloat(location && location.latitude);
	var lng = parseFloat(location && location.longitude);
	startTime = parseInt(startTime);
	endTime = parseInt(endTime) || startTime + 3 * 3600;
	if (!startTime || !(lat > 14 && lat < 72 && lng > -170 && lng < -50)
	|| endTime * 1000 < Date.now()) {
		return '';
	}
	function _local(seconds) {
		var options = {
			year: 'numeric', month: '2-digit', day: '2-digit',
			hour: '2-digit', minute: '2-digit', hourCycle: 'h23'
		};
		var zone = stream.getAttribute('timezoneName');
		if (zone) {
			options.timeZone = zone;
		}
		var p = {};
		new Intl.DateTimeFormat('en-US', options).formatToParts(new Date(seconds * 1000))
		.forEach(function (part) {
			p[part.type] = part.value;
		});
		return p.year + '-' + p.month + '-' + p.day + 'T' + p.hour + ':' + p.minute;
	}
	return 'https://spothero.com/search?' + new URLSearchParams({
		kind: 'address',
		latitude: lat,
		longitude: lng,
		search_string: location.address || location.venue || '',
		starts: _local(startTime),
		ends: _local(endTime),
		view: 'dl'
	}).toString();
}

Q.Tool.define("Calendars/event", function (options) {
	var tool = this;
	var state = tool.state;
	var userId = Users.loggedInUserId();

	tool.modePrepayment = Q.getObject("Event.mode.prepayment", Calendars);

	state.publisherId = state.publisherId
		|| Q.getObject("stream.publisherId", state)
		|| Q.getObject("stream.fields.publisherId", state);
	state.streamName = state.streamName
		|| Q.getObject("stream.name", state)
		|| Q.getObject("stream.fields.name", state);

	Q.Assets.Payments.load();

	if (tool.modePrepayment) {
		tool.element.setAttribute("data-modePrepayment", tool.modePrepayment);
	}
	tool.element.setAttribute("data-mode", state.mode);

	tool.avatarsToRefresh = [];
	tool.rsvpMessages = {};
	tool.closeEventConfirm = tool.text.event.tool.CloseEvent.confirm;

	var pipe = new Q.Pipe(['appTexts', 'labels'], tool.refresh.bind(tool));

	// what to call the people and animals a customer registers, set by the organizer (see Calendars_RelatedParticipants)
	tool.relatedParticipantKinds = {};
	if (Q.getObject("Assets.service.relatedParticipants", Q)) {
		Q.req('Calendars/relatedParticipants', ['relatedParticipantLabels', 'relatedParticipantDropOff'], function (err, response) {
			tool.relatedParticipantKinds = (!err && Q.getObject('slots.relatedParticipantLabels', response)) || {};
			tool.relatedParticipantDropOff = !err && !!Q.getObject('slots.relatedParticipantDropOff', response);
			pipe.fill('labels')();
		}, {fields: {publisherId: state.publisherId, streamName: state.streamName}});
	} else {
		pipe.fill('labels')();
	}

	Q.Text.get(Users.communityId + '/content', function (err, content) {
		var msg = Q.firstErrorMessage(err, content);
		if (msg) {
			return console.error(msg);
		}
		tool.appText = content;
		tool.appTextRelatedParticipants = Q.getObject(
			"assets.service.relatedParticipants", tool.appText
		);
		pipe.fill('appTexts')();
	});

	Streams.Stream.onMessage(
		state.publisherId, state.streamName, 'Streams/changed'
	).set(function (message) {
		var instructions = JSON.parse(message.instructions);
		var newTitle = Q.getObject(["changes", "title"], instructions);
		if (newTitle) {
			Q.handle(state.onTitleChanged, tool, [newTitle]);
		}
	}, tool);

	Streams.Stream.onMessage(
		state.publisherId, state.streamName, 'Calendars/event/changed'
	).set(function () {
		tool.reload();
	}, tool);

	Streams.Stream.onMessage(
		state.publisherId, state.streamName, 'Calendars/going'
	).set(function (message) {
		if (message.byUserId !== userId) {
			return;
		}
		if (!tool.stream) {
			// the first refresh has not fetched the event yet, and it fetches this person's participant with it
			return;
		}
		var instructions = JSON.parse(message.instructions);
		var going = instructions.going;
		tool.stream.participant = new Streams.Participant(instructions.participant);
		tool.refreshParticipants({ participant: instructions.participant });
		tool.updateInterface(going);
	}, tool);

	Streams.Stream.onMessage(
		state.publisherId, state.streamName, 'Streams/extra/changed'
	).set(function (message) {
		tool._setRsvpMessage(message.byUserId, message.content);
	}, tool);

	Streams.Stream.onMessage(
		state.publisherId, state.streamName, 'Calendars/event/webrtc/started'
	).set(function (message) {
		tool._setWebrtcActive(true);
	}, tool);

	Streams.Stream.onMessage(
		state.publisherId, state.streamName, 'Calendars/event/webrtc/ended'
	).set(function (message) {
		tool._setWebrtcActive(false);
	}, tool);

	Streams.Stream.onMessage(
		state.publisherId, state.streamName, 'Streams/participant/extraUpdated'
	).set(function (message) {
		var instructions = JSON.parse(message.instructions);
		tool.refreshParticipants({ participant: instructions.participant });
	}, tool);

	// accepting an invite to this event continues on to the same thing
	// the "Request to Attend" button does
	Streams.onInviteResolved.set(function (accepted, params) {
		var invited = Q.getObject('stream.fields', params)
			|| Q.getObject('stream', params) || {};
		if (!accepted
		|| invited.publisherId !== state.publisherId
		|| invited.name !== state.streamName) {
			return;
		}
		tool.going('yes');
	}, tool);
},

{
	publisherId: null,
	streamName: null,
	show: {
		hosts: true,
		going: true,
		deal: false,
		participants: false,
		promote: false,
		moreInfo: false,
		registration: false,
		checkin: false,
		attendance: false,
		myqr: false,
		closeEvent: false,
		adminRecurring: false,
		trips: false,
		presentation: false,
		chat: false,
		time: true,
		reminders: false,
		location: true,
		interests: true,
		eventType: false,
		openTo: true,
		teleconference: false,
		webrtc: false,
		livestream: false,
		games: false
	},
	mode: Q.getObject("Communities.event.mode", Q) || "classic",
	autoStartWebrtc: true,
	eventRecurring: null,
	hideParticipants: false,
	relatedParticipants: {
		currency: 'credits',
		showMath: true
	},
	skipClickable: [
		".Travel_aspect_trips",
		".Streams_aspect_relatedParticipants",
		".Q_aspect_when",
		".Streams_aspect_interests"
	],
	onRefresh: new Q.Event(),
	onGoing: new Q.Event(),
	onTitleChanged: new Q.Event(),
	onInvoke: Q.Event.factory(),
	onPaid: new Q.Event()
},

{
	refresh: function () {
		var tool = this;
		var $te = $(tool.element);
		var state = tool.state;
		var userId = Users.loggedInUserId();

		Streams.retainWith(tool).get(
			state.publisherId, state.streamName,
			function (err, eventStream, extra) {
				var stream = tool.stream = this;

				var paymentType = Q.getObject("type", stream.getAttribute('payment'));
				var startTime = parseInt(stream.getAttribute('startTime'));
				var endTime = parseInt(stream.getAttribute('endTime'));

				stream.onStarted.add(function () {
					$te.addClass("Calendars_event_started Calendars_event_happening");
				}, tool);
				stream.onEnded.add(function () {
					$te.removeClass("Calendars_event_happening")
						.addClass("Calendars_event_ended");
				}, tool);

				tool.participants = Q.getObject("participants", extra) || [];

				var participantsOrdering = [];
				Q.each(tool.participants, function (userId, participant) {
					tool.rsvpMessages[userId] = participant.getExtra('content') || '';
					if (participant.testRoles(['leader', 'speaker', 'host', 'staff'])) {
						participantsOrdering.push(userId);
					}
				});

				$te.attr('data-payment', paymentType || '');

				if (!Streams.isStream(stream)
				|| !!Q.getObject(["fields", "closedTime"], stream)) {
					Q.alert(tool.text.event.EventAlreadyClosed);
					tool.remove();
					return;
				}

				var isAdmin = state.isAdmin = stream.testWriteLevel('close');
				var isScreener = state.isScreener = stream.participant
					&& stream.participant.testRoles('screener');
				if (isAdmin) {
					$te.attr("data-admin", true).attr("data-screener", true);
				}
				if (isScreener) {
					$te.attr("data-screener", true);
				}

				stream.onAttribute('state').set(function (attributes, k) {
					if (attributes[k] !== "closed") {
						return;
					}
					Q.handle(state.onInvoke("close"), tool, [stream]);
					if (tool && !tool.removed) {
						Q.Tool.remove(tool.element);
					}
				}, tool);

				tool.setShow();

				state.relatedParticipants.participants = Q.extend(
					{}, Q.getObject("Assets.service.relatedParticipants", Q)
				);

				var location = JSON.parse(stream.fields.location || null)
					|| Places.Location.fromStream(stream);
				var venue = location.venue;
				var address = location.address;
				if (Q.typeOf(venue) === 'string'
				&& Q.typeOf(address) === 'string'
				&& venue.length > 0 && address.includes(venue)) {
					state.venueRedundant = true;
				}

				var interests = Calendars.Event.getInterests(stream);
				var interestTitle = [];
				for (var i in interests) {
					interestTitle.push(interests[i].title);
				}

				var labelTitles = stream.getAttribute('labelTitles');
				labelTitles = labelTitles && labelTitles.join(', ');

				var fields = Q.extend({}, state, {
					parkingUrl: _parkingUrl(stream, location, startTime, endTime),
					interestTitles: interestTitle,
					location: location,
					stream: stream,
					startTime: startTime,
					endTime: endTime,
					icon: state.icon || stream.iconUrl('1000x'),
					peopleMin: stream.getAttribute('peopleMin')
						|| Q.getObject("Event.defaults.peopleMin", Calendars) || 0,
					peopleMax: stream.getAttribute('peopleMax')
						|| Q.getObject("Event.defaults.peopleMax", Calendars) || 100,
					labelTitles: labelTitles,
					relatedParticipants: state.relatedParticipants.participants,
					authorizedToEdit: stream.testWriteLevel('edit'),
					text: tool.text,
					icons: tool.icons,
					hasTeleconference: !!state.teleconference,
					hasLivestream: !!stream.getAttribute('livestream'),
					askRsvpMessage: !!stream.getAttribute('askRsvpMessage')
				});

				Q.Template.render('Calendars/event/tool', fields, function (err, html) {
					if (err) {
						return;
					}
					Q.replace(tool.element, html);

					// those not offered the ride buttons still learn that there are rides
					if (Q.plugins.Travel && state.show.location && !state.show.trips) {
						_ridesNote(tool, stream);
					}

					tool._setupParticipants(fields, participantsOrdering);
					tool._setupEndTime(startTime, endTime);
					tool.getPaymentInfo();
					tool.$goingElement = tool.$(".Calendars_going_prompt .Calendars_going");

					setTimeout(function () {
						Q.activate(tool.element, function () {
							tool._afterActivate(stream, eventStream);
						});
					}, 0);
				}, { tool: tool });
			},
			{
				withParticipant: true,
				fields: ['subscriptionRules', 'subscriptionRules'],
				participants: 100,
				withRelatedFromTotals: ['Calendars/recurring']
			}
		);
	},

	_afterActivate: function (stream, eventStream) {
		var tool = this;
		var state = tool.state;
		var userId = Users.loggedInUserId();

		// a place held for the viewer by the waitlist is booked the way any place is
		var waitlistTool = tool.child('Calendars_waitlist');
		if (waitlistTool) {
			waitlistTool.state.onBook.set(function () {
				tool.going('yes');
			}, tool);
		}

		tool.participantsTool = tool.child('Streams_participants');
		if (tool.participantsTool) {
			tool.participantsTool.state.touchlabel = tool._rsvpLabel.bind(tool);
			if (stream.getAttribute('askRsvpMessage')) {
				tool.participantsTool.element.style.display = 'flex';
			}
			tool.participantsTool.Q.onStateChanged('count').add(function () {
				var el = tool.participantsTool.element;
				// messages are shown on the avatars, so events that ask for them
				// always show who is going
				if (state.hideParticipants === false
				|| stream.getAttribute('askRsvpMessage')
				|| this.state.count > (parseInt(state.hideParticipants) || 0)
				|| stream.getAttribute("userId") === userId) {
					el.style.display = 'flex';
				} else {
					el.style.display = 'none';
				}
			});
		}

		tool.$('.Calendars_going span').on(Q.Pointer.end, function () {
			var $this = $(this);
			if (Q.Pointer.canceledClick || $this.hasClass('Q_selected')) {
				return;
			}
			tool.going($this.attr('data-going'));
		});

		var $unseen = tool.$('.Streams_aspect_chats .Calendars_info_unseen');
		if ($unseen.length) {
			Q.Streams.Message.Total.setUpElement(
				$unseen[0],
				state.publisherId, state.streamName,
				'Streams/chat/message', tool
			);
			setTimeout(function () {
				$unseen.removeAttr('data-state');
			}, 1000);
		}

		tool.$('.Calendars_rsvpMessage_edit').on(Q.Pointer.fastclick, function () {
			tool.editRsvpMessage();
			return false;
		});

		if (userId) {
			stream.getParticipant(userId, function (err, participant) {
				var msg = Q.firstErrorMessage(err);
				if (msg) {
					console.warn(msg);
					tool.updateInterface('no', true);
				} else {
					if (participant) {
						tool._setRsvpMessage(userId, participant.getExtra('content'));
					}
					tool.updateInterface(
						participant && participant.getExtra('going'), true
					);
				}
			});
		} else {
			tool.updateInterface('no', true);
		}

		tool.$('.Calendars_info .Q_button').on('click.Calendars_event', function () {
			var $this = $(this);
			var aspect = $this.attr('data-invoke');

			if (aspect === 'checkin') {
				return tool._handleCheckin();
			}

			if (aspect === 'attendance') {
				return tool._openAttendance();
			}

			Q.handle(state.onInvoke(aspect), tool, [stream, $this]);
		});

		if (state.show.eventType) {
			var eventType = stream.getAttribute("eventType");
			eventType = Q.getObject(
				['communities', 'events', 'types', eventType], tool.text
			) || eventType;
			tool.$(".Calendars_aspect_eventType .Calendars_info_content")
				.html(eventType);
		}

		tool._setupEditing(stream);
		tool._setupRecurring(eventStream);
		tool._setupCloseEvent();
		tool._setupRelatedParticipants(stream);
		tool._setupReminders();

		var going = new URLSearchParams(window.location.search).get('going');
		if (going) {
			tool.updateInterface(going);
		}

		Q.handle(state.onRefresh, tool);
	},

	/**
	 * Mount the host's editing controls and the event's extensions
	 */
	_setupEditing: function (stream) {
		var tool = this;
		var state = tool.state;
		var locked = stream.getAttribute('lockedFields') || [];
		if (locked.indexOf('title') >= 0) {
			tool.$('.Calendars_event_title .Streams_inplace_tool').css('pointer-events', 'none');
		}
		if (locked.indexOf('description') >= 0) {
			tool.$('.Calendars_event_description .Streams_inplace_tool').css('pointer-events', 'none');
		}

		var $extensions = tool.$('.Calendars_event_extensions');
		if (!Q.isEmpty(Calendars.Event.extensions) && $extensions.length) {
			$('<div>').tool('Calendars/event/extensions', {
				publisherId: state.publisherId,
				streamName: state.streamName
			}, 'extensions').appendTo($extensions).activate();
		}
		var $edit = tool.$('.Calendars_event_edit');
		if ($edit.length) {
			$('<div>').tool('Calendars/event/edit', {
				stream: stream,
				isAdmin: !!state.isAdmin
			}, 'edit').appendTo($edit).activate();
		}
	},

	/**
	 * Fetch the event again and re-render, after it was changed
	 * @method reload
	 */
	reload: function () {
		var tool = this;
		var state = tool.state;
		Streams.get.force(state.publisherId, state.streamName, function (err) {
			if (!Q.firstErrorMessage(err)) {
				tool.stream = this;
				tool.refresh();
			}
		}, { withParticipant: true, participants: 100 });
	},

	_setupParticipants: function (fields, ordering) {
		var tool = this;
		var state = tool.state;
		var $participants = tool.$(".Calendars_event_participants");

		if (!$participants.length || !tool.stream
		|| (!tool.stream.getAttribute('askRsvpMessage')
		&& tool.stream.fields.participatingCount < fields.peopleMin)) {
			return;
		}

		$participants[0].forEachTool("Users/avatar", function () {
			if (this.state.userId) {
				tool.refreshParticipants({ avatar: this });
				tool._setTouchlabel(this.element, this.state.userId);
			}
		});

		$participants.tool("Streams/participants", {
			max: state.peopleMax,
			maxShow: Q.getObject("Event.defaults.participants.maxShow", Calendars),
			showSummary: false,
			showControls: true,
			showBlanks: Q.getObject("Event.defaults.participants.showBlanks", Calendars),
			publisherId: state.publisherId,
			streamName: state.streamName,
			ordering: ordering,
			touchlabel: tool._rsvpLabel.bind(tool),
			invite: { readLevel: 25 },
			avatar: { icon: '40' }
		});
	},

	refreshParticipants: function (params) {
		var tool = this;
		var state = tool.state;

		var definedAvatar = Q.getObject("avatar", params);
		if (Q.typeOf(definedAvatar) === 'Q.Tool'
		&& definedAvatar.name === "users_avatar"
		&& definedAvatar.state.userId) {
			tool.avatarsToRefresh.push(definedAvatar);
		} else {
			definedAvatar = null;
		}

		var definedParticipant = Q.getObject("participant", params);
		if (definedParticipant) {
			definedParticipant = new Streams.Participant(definedParticipant);
			Q.setObject(
				"participants." + definedParticipant.userId,
				definedParticipant, tool
			);
		} else {
			definedParticipant = null;
		}

		Streams.get(state.publisherId, state.streamName, function (err) {
			if (Q.firstErrorMessage(err)) {
				return;
			}
			Q.handle(state.onRefresh, tool);
		});

		Q.each(tool.participants, function (i, participant) {
			if (participant.state !== 'participating') {
				return;
			}
			if (definedParticipant && definedParticipant.userId !== participant.userId) {
				return;
			}

			Q.each(tool.avatarsToRefresh, function (j, avatar) {
				if (definedAvatar && definedAvatar.id !== avatar.id) {
					return;
				}
				if (avatar.state.userId !== participant.userId) {
					return;
				}
				if (avatar.removed || !avatar.element.isConnected) {
					tool.avatarsToRefresh.splice(j, 1);
					return;
				}

				Calendars.Event.updateParticipants({
					participant: participant,
					avatar: avatar,
					type: tool._getParticipantType(participant)
				});
			});
		});
	},

	/**
	 * Prompt the logged-in user to change the message they left when RSVPing
	 * @method editRsvpMessage
	 */
	editRsvpMessage: function () {
		var tool = this;
		var going = $(tool.element).attr('data-going');
		if (going !== 'yes' && going !== 'maybe') {
			return;
		}
		tool._promptRsvpMessage(function (message) {
			if (message === null) {
				return;
			}
			tool._saveGoing(going, message).catch(function (err) {
				console.warn(err);
			});
		});
	},

	_rsvpText: function () {
		return Q.extend({
			Title: "Your message",
			Prompt: "What are you bringing? Or leave a note for the others.",
			Placeholder: "",
			Save: "Save",
			Continue: "Continue",
			Add: "Add a message",
			Edit: "Edit"
		}, Q.getObject('event.tool.rsvpMessage', this.text));
	},

	_promptRsvpMessage: function (callback, ok) {
		var text = this._rsvpText();
		Q.prompt(text.Prompt, callback, {
			title: text.Title,
			ok: ok || text.Save,
			placeholder: text.Placeholder,
			maxLength: 100,
			initialText: this.rsvpMessages[Users.loggedInUserId()] || '',
			noClose: false
		});
	},

	_setRsvpMessage: function (userId, message) {
		var tool = this;
		tool.rsvpMessages[userId] = message || '';
		var $avatar = tool.participantsTool && tool.participantsTool.avatarExists(userId);
		if ($avatar && $avatar.length) {
			tool._setTouchlabel($avatar[0], userId);
		}
		if (userId === Users.loggedInUserId()) {
			tool._updateRsvpRow();
		}
	},

	// the message someone left, for the "See All" dialog of participants
	_rsvpLabel: function (userId, participant) {
		if (!this.stream || !this.stream.getAttribute('askRsvpMessage')) {
			return null;
		}
		if (userId in this.rsvpMessages) {
			return this.rsvpMessages[userId];
		}
		var extra = participant && participant.extra;
		if (typeof extra === 'string') {
			try {
				extra = JSON.parse(extra);
			} catch (e) {
				extra = null;
			}
		}
		return extra && extra.content;
	},

	_setTouchlabel: function (element, userId) {
		if (!this.stream || !this.stream.getAttribute('askRsvpMessage')) {
			return;
		}
		var message = this.rsvpMessages[userId];
		if (message) {
			// touchlabels are rendered as HTML, so the message must be escaped
			element.setAttribute('data-touchlabel', message.encodeHTML());
		} else {
			element.removeAttribute('data-touchlabel');
		}
	},

	_updateRsvpRow: function () {
		var tool = this;
		var $row = tool.$('.Calendars_rsvpMessage');
		if (!$row.length) {
			return;
		}
		var going = $(tool.element).attr('data-going');
		var message = tool.rsvpMessages[Users.loggedInUserId()] || '';
		var text = tool._rsvpText();
		$row.prop('hidden', going !== 'yes' && going !== 'maybe');
		$row.find('.Calendars_rsvpMessage_text')
			.text(message ? '\u201C' + message + '\u201D' : '');
		$row.find('.Calendars_rsvpMessage_edit')
			.text(message ? text.Edit : text.Add);
	},

	_getParticipantType: function (participant) {
		var tool = this;
		var userId = Users.loggedInUserId();

		var type = Calendars.Event.participantTypes(participant, {
			paymentRequired: Q.getObject("type", tool.stream.getAttribute('payment')) === 'required'
		});

		// keep the side effect: flag the current user's role on the tool element
		if (userId && participant.userId === userId) {
			Q.each(['leader', 'host', 'speaker', 'staff'], function (i, role) {
				if (type.indexOf(role) >= 0) {
					$(tool.element).attr("data-" + role, true);
				}
			});
		}

		return type;
	},

	_setWebrtcActive: function (active) {
		$(this.element).attr("data-webrtc", active ? "true" : "false");
	},

	eventIsHappening: function () {
		var stream = this.stream;
		var now = Date.now();
		var start = stream.getAttribute('startTime') * 1000;
		var end = stream.getAttribute('endTime') * 1000;
		return start < now && end > now;
	},

	eventEnded: function () {
		return this.stream.getAttribute('endTime') * 1000 < Date.now();
	},

	getGoing: function (userId, callback) {
		Streams.get(this.state.publisherId, this.state.streamName, function (err, stream) {
			if (Q.firstErrorMessage(err)) {
				return;
			}
			stream.getParticipant(userId, function (err, participant) {
				if (Q.firstErrorMessage(err)) {
					return;
				}
				Q.handle(callback, stream, [
					participant && participant.getExtra('going')
				]);
			});
		});
	},

	_setupEndTime: function (startTime, endTime) {
		if (!endTime) {
			return;
		}
		var options = {
			relative: false,
			time: endTime * 1000,
			capitalized: true
		};
		var sameDay = new Date(startTime * 1000).setHours(0, 0, 0, 0)
			=== new Date(endTime * 1000).setHours(0, 0, 0, 0);
		if (sameDay) {
			options.format = "%l:%M %P";
		}
		this.$(".Calendars_event_endTime").tool("Q/timestamp", options);
	},

	teleconferenceState: function () {
		if (this.eventEnded()) {
			return 'ended';
		}
		if (this.eventIsHappening()) {
			return 'happening';
		}
		return 'waiting';
	},

	getPaymentStatus: function () {
		var state = this.state;
		return new Q.Promise(function (resolve, reject) {
			Q.req('Calendars/payment', ['status', 'info'], function (err, response) {
				var msg = Q.firstErrorMessage(err, response && response.errors);
				if (msg) {
					return reject(msg);
				}
				resolve(response);
			}, {
				fields: {
					publisherId: state.publisherId,
					eventId: state.streamName.split('/').pop(),
					clientId: Q.clientId()
				}
			});
		});
	},

	getPaymentInfo: function () {
		var tool = this;
		var state = tool.state;
		var $el = tool.$('.Calendars_payment');
		var payment = tool.stream && tool.stream.getAttribute('payment');
		if (!payment) {
			return Q.Promise.resolve();
		}

		state.payment = {};
		state.payment.content = tool.text.payment.info[payment.type]
			.interpolate(payment);
		state.payment.description = tool.stream.fields.title;

		Q.each(['amount', 'currency', 'type'], function (i, key) {
			state.payment[key] = payment[key];
		});
		state.payment.credits = Q.Assets.Credits.convertToCredits(
			payment.amount, payment.currency
		);

		$el.html(state.payment.content).show();

		if (!Users.loggedInUserId()) {
			return;
		}

		tool.getPaymentStatus().then(function (data) {
			if (!state.payment) {
				return;
			}
			state.payment.isAssetsCustomer = Q.getObject(
				"slots.info.isAssetsCustomer", data
			);
			var status = Q.getObject("slots.status", data);
			if (status) {
				state.payment.content += ' (' + tool.text.payment.info.paid + ')';
				state.payment.date = status.insertedTime;
			}
		}).catch(function (err) {
			console.warn(err);
		}).then(function () {
			$el.html(state.payment.content);
		});
	},

	going: function (going, callback, options) {
		var tool = this;
		var $te = $(tool.element);
		var state = tool.state;
		var userId = Users.loggedInUserId();

		var paymentType = Q.getObject("payment.type", state);
		var paymentAmount = Q.getObject("payment.amount", state);
		var paymentCurrency = Q.getObject("payment.currency", state);


		function revertUI () {
			tool._rideQuestionDone();
			Q.handle(callback, tool, [false]);
			if (tool.$goingElement) {
				tool.$goingElement.removeClass("Q_working");
			}
		}
		function finalizeUI () {
			tool.updateInterface(going);
			Q.handle(callback, tool, [true]);
			if (going === 'yes') {
				tool._askAboutRide();
			}
		};

		if (!userId) {
			Users.login({
				onSuccess: {
					"Users": function () {
						tool.going(going, callback, options);
					}
				},
				onCancel: function () {
					revertUI();
				}
			});
			return false;
		}

		if ($te.attr("data-going") === going) {
			Q.handle(callback, tool, [false]);
			return false;
		}

		if (tool.$goingElement) {
			tool.$goingElement.addClass("Q_working");
		}

		var isPublisher = (userId === state.publisherId);

		if (going === "no") {
			return tool._confirmCancellation()
				.then(function (ok) {
					if (!ok) {
						return revertUI();
					}
					return tool._saveGoing("no").then(finalizeUI);
				})
				.catch(revertUI);
		}

		if (going === "yes" && tool.modePrepayment
		&& !Q.getObject("payToAttend", options)) {
			if (!tool.stream.getAttribute('payment')
			|| Q.getObject("payment.isAssetsCustomer", state)) {
				return tool.going("maybe", callback, options);
			}
			Q.Assets.Credits.buy({
				amount: 1,
				currency: "USD",
				skipDialog: true,
				reason: 'EventParticipation',
				onSuccess: function () {
					state.payment.isAssetsCustomer = true;
					tool.going("maybe", callback, options);
				},
				onFailure: function () {
					revertUI();
				}
			});
			return;
		}

		if (!tool.checkRelatedParticipants()) {
			tool.addRelatedParticipants({
				callback: function (ok) {
					if (ok) {
						tool.going(going, callback, options);
					} else {
						revertUI();
					}
				}
			});
			return false;
		}

		var message = Q.getObject("message", options);
		if (!Q.getObject("asked", options)
		&& (tool.stream.getAttribute('askRsvpMessage') || !Q.isEmpty(Calendars.Event.extensions))) {
			tool._askBeforeRsvp(going, function (answers) {
				if (answers === null) {
					return revertUI(); // closed the dialog, so don't RSVP
				}
				tool.going(going, callback, Q.extend({asked: true}, options, answers));
			});
			return false;
		}
		var extensions = Q.getObject("extensions", options);

		// set before saving, because onGoing can fire while it is still saving
		if (going === "yes") {
			tool._expectRideQuestion();
		}

		if (isPublisher || state.isAdmin || !state.payment || going === "maybe") {
			return tool._saveGoing(going, message, extensions)
				.then(finalizeUI)
				.catch(revertUI);
		}

		tool._saveGoing(going, message, extensions)
			.then(finalizeUI)
			.catch(revertUI);

		if (paymentType === "optional") {
			tool._showDonationDialog(paymentAmount, paymentCurrency);
			return;
		}
	},

	/**
	 * Ask the guest for a message and for what extensions need, in one dialog.
	 * Calls back with {message, extensions}, or null if the dialog was closed.
	 */
	_askBeforeRsvp: function (going, callback) {
		var tool = this;
		var state = tool.state;
		var askMessage = tool.stream.getAttribute('askRsvpMessage');
		function _messageOnly() {
			if (!askMessage) {
				return callback({});
			}
			tool._promptRsvpMessage(function (entered) {
				callback(entered === null ? null : {message: entered});
			}, tool._rsvpText().Continue);
		}
		if (Q.isEmpty(Calendars.Event.extensions)) {
			return _messageOnly();
		}
		Q.addScript('{{Calendars}}/js/extensions.js', function () {
			var E = Calendars.Extensions;
			E.fetch(state.publisherId, state.streamName, function (err, data) {
				if (err) {
					// saving without their choices would only be refused
					Q.alert(err);
					return callback(null);
				}
				var bring = Q.getObject(['enabled', 'Calendars/bring'], data);
				if (!bring) {
					return _messageOnly();
				}
				E.text(function (text) {
					var list = E.bringList(bring, text);
					var rsvp = tool._rsvpText();
					var $content = $('<div>').append(list.element);
					var $message = null;
					if (askMessage) {
						$message = $('<input type="text" maxlength="100" name="rsvpMessage">')
							.attr('placeholder', rsvp.Placeholder)
							.val(tool.rsvpMessages[Users.loggedInUserId()] || '');
						$content.append($('<label class="Calendars_field">').text(rsvp.Prompt).append($message));
					}
					E.dialog({
						title: text.extensions.bring.Choose,
						content: $content,
						ok: rsvp.Continue,
						getValue: function () {
							var value = list.getValue();
							if (going === 'yes' && value.items.length < list.required()) {
								Q.alert(text.extensions.ChooseAtLeast.interpolate({count: list.required()}));
								return;
							}
							return {
								message: $message ? $message.val() : undefined,
								extensions: {'Calendars/bring': value}
							};
						},
						callback: callback
					});
				});
			});
		});
	},

	/**
	 * If a cancellation schedule keeps part of what the user paid, say how much before they cancel.
	 * With no schedule (the default) there is no fee and this resolves true without asking anything.
	 * @method _confirmCancellation
	 * @return {Q.Promise} resolves true to go ahead, false to keep the booking
	 */
	_confirmCancellation: function () {
		var tool = this;
		var state = tool.state;
		return new Q.Promise(function (resolve) {
			if (Q.getObject("payment.type", state) !== "required") {
				return resolve(true);
			}
			var eventId = state.streamName.split('/').pop();
			Q.req("Calendars/cancellation", ["preview"], function (err, response) {
				var preview = !err && response && response.slots && response.slots.preview;
				if (!preview || !(preview.fee > 0)) {
					return resolve(true);
				}
				var text = tool.text.event.tool;
				Q.confirm(text.CancellationFee.interpolate(preview), function (reply) {
					resolve(!!reply);
				}, {
					title: text.CancelReservation,
					ok: text.CancelAnyway,
					cancel: text.KeepBooking,
					noClose: true
				});
			}, {
				fields: { publisherId: state.publisherId, eventId: eventId }
			});
		});
	},

	/**
	 * After someone says they're coming, let them offer a ride or ask for one.
	 * Turned on by the "Calendars"/"event"/"askAboutRide" config.
	 * Use afterRideQuestion() to open other dialogs once this one is closed.
	 */
	_askAboutRide: function () {
		var tool = this;
		if (!tool._shouldAskAboutRide()) {
			return tool._rideQuestionDone();
		}
		// the widget appears, and loads this person's rides, once the tool has refreshed
		var attempts = 20;
		(function _ask() {
			if (tool.removed) {
				return tool._rideQuestionDone();
			}
			var element = tool.element.querySelector('.Travel_trips_tool');
			var trips = element && Q.Tool.from(element, 'Travel/trips');
			if (!trips || trips.passengerSubscribed === undefined) {
				return --attempts ? setTimeout(_ask, 500) : tool._rideQuestionDone();
			}
			// data-going is set on people who are already driving or riding
			if (element.getAttribute('data-going')) {
				return tool._rideQuestionDone();
			}
			trips.selectNeedOffer(undefined, function (chose) {
				tool._rideQuestionDone(chose);
			});
		})();
	},

	_shouldAskAboutRide: function () {
		return !!Calendars.Event.askAboutRide && !!Q.plugins.Travel
			&& !!this.stream.fields.location
			&& Number(this.stream.getAttribute('startTime')) * 1000 > Date.now();
	},

	_expectRideQuestion: function () {
		if (!this.rideQuestionQueue && this._shouldAskAboutRide()) {
			this.rideQuestionQueue = [];
		}
	},

	_rideQuestionDone: function (chose) {
		var tool = this;
		var queue = tool.rideQuestionQueue;
		delete tool.rideQuestionQueue;
		Q.each(queue, function () {
			Q.handle(this, tool, [chose]);
		});
	},

	/**
	 * Call a function once the "offer or need a ride" question is over,
	 * or right away if it isn't being asked.
	 * @method afterRideQuestion
	 * @param {Function} callback Receives true if they went on to need or offer
	 *  a ride, so the caller can avoid opening something over it
	 */
	afterRideQuestion: function (callback) {
		if (this.rideQuestionQueue) {
			return this.rideQuestionQueue.push(callback);
		}
		Q.handle(callback, this);
	},

	_saveGoing: function (targetGoing, message, extensions) {
		var tool = this;
		var state = tool.state;

		return new Q.Promise(function (resolve, reject) {
			Q.req(
				"Calendars/going",
				["stream", "participant", "payment", "paid"],
				function (err, response) {
					var msg = Q.firstErrorMessage(err, response);
					if (msg) {
						Q.alert(msg, { title: "Sorry" });
						return reject(msg);
					}

					Streams.Stream.get(state.publisherId, state.streamName, function () {
						var slots = response.slots || {};
						tool.stream = this;

						if (slots.participant && targetGoing !== "no") {
							var saved = new Streams.Participant(slots.participant);
							tool._setRsvpMessage(saved.userId, saved.getExtra('content'));
						}

						this.refresh(function () {
							if (slots.participant) {
								tool.participant = new Streams.Participant(slots.participant);
							}

							var details = slots.payment && slots.payment.details;
							if (details && details.intent && details.intent.instructions) {
								tool._handleStripeIntent(details, targetGoing, resolve, reject);
								return;
							}

							if (slots.paid) {
								Q.handle(state.onPaid, tool, [slots.payment]);
							}

							resolve(response);
						}, {
							getOptions: {
								withParticipant: true
							},
							messages: true,
							unlessSocket: true
						});
					});
				},
				{
					method: "post",
					fields: Q.extend(tool._goingFields(targetGoing),
						message === undefined ? {} : {message: message},
						extensions ? {extensions: JSON.stringify(extensions)} : {})
				}
			);
		});
	},

	/**
	 * The fields posted to Calendars/going. If the customer picked related participants in the dialog,
	 * they go along with a "yes", and are sent once.
	 * @method _goingFields
	 * @param {String} targetGoing "yes", "maybe" or "no"
	 * @return {Object}
	 */
	_goingFields: function (targetGoing) {
		var state = this.state;
		var fields = {
			publisherId: state.publisherId,
			eventId: state.streamName.split("/").pop(),
			going: targetGoing,
			clientId: Q.clientId()
		};
		if (targetGoing === "yes" && Q.isArrayLike(state.relatedParticipantsSelected)
		&& state.relatedParticipantsSelected.length) {
			fields.relatedParticipants = state.relatedParticipantsSelected.map(function (r) {
				return {publisherId: r.publisherId, streamName: r.streamName};
			});
		}
		if (targetGoing !== "maybe") {
			state.relatedParticipantsSelected = null;
		}
		return fields;
	},

	_handleStripeIntent: function (details, targetGoing, resolve, reject) {
		var tool = this;
		var state = tool.state;
		var instructions = details.intent.instructions;

		Q.Assets.Credits.buy({
			intentToken: details.intentToken,
			amount: instructions.amount,
			currency: instructions.currency,
			skipDialog: true,
			reason: 'EventParticipation',
			metadata: {
				toPublisherId: instructions.toPublisherId || '',
				toStreamName: instructions.toStreamName || ''
			},
			onSuccess: function () {
				Q.handle(state.onPaid, tool);
				state.payment.isAssetsCustomer = true;

				var $throbber = tool._showPaymentThrobber();
				var resolved = false;

				function _done(going) {
					if (resolved) return;
					resolved = true;
					Q.Socket.onEvent('Users/intentComplete', '/Q')
						.remove(tool);
					Streams.Stream.onMessage(
						state.publisherId, state.streamName,
						'Calendars/going'
					).remove('Calendars_event_payment');
					tool._removePaymentThrobber($throbber);
					// Q.handle(state.onGoing, tool, [going, tool.stream]);
					tool.refresh();
					resolve(going);
				}

				// Fast path: intent complete via socket
				Q.Socket.onEvent('Users/intentComplete', '/Q')
				.set(function (data) {
					if (data && data.token === details.intentToken) {
						_done(targetGoing);
					}
				}, tool);

				// Also listen for going message (if user has access)
				Streams.Stream.onMessage(
					state.publisherId, state.streamName,
					'Calendars/going'
				).set(function (message) {
					if (message.byUserId !== Q.Users.loggedInUserId()) {
						return;
					}
					var instructions = JSON.parse(message.instructions);
					if (instructions.going === targetGoing) {
						_done(targetGoing);
					}
				}, 'Calendars_event_payment');

				// Fallback: poll participant state with backoff
				var attempts = 0;
				var maxAttempts = 10;
				var delay = 1000;

				function _poll() {
					if (resolved) return;
					Streams.Participant.get.force(
						state.publisherId, state.streamName,
						Q.Users.loggedInUserId(),
						function (err, participant) {
							if (resolved) return;
							if (!err && participant
							&& participant.getExtra('going') === targetGoing) {
								_done(targetGoing);
								return;
							}
							if (++attempts >= maxAttempts) {
								_done(targetGoing);
								return;
							}
							delay = Math.min(delay * 1.5, 5000);
							setTimeout(_poll, delay);
						}
					);
				}
				_poll();
			},
			onFailure: function (err) {
				if (tool.$goingElement) {
					tool.$goingElement.removeClass("Q_working");
				}
				reject(err || "payment_failed");
			}
		});
	},

	/**
	 * Show a centered throbber overlay while payment processes.
	 * @method _showPaymentThrobber
	 * @private
	 * @return {jQuery} The throbber element for later removal
	 */
	_showPaymentThrobber: function () {
		var zIndex = Q.zIndexTopmost() + 1;
		var $throbber = $('<div class="Calendars_event_payment_throbber">')
			.css({
				position: 'fixed',
				top: 0,
				left: 0,
				right: 0,
				bottom: 0,
				display: 'flex',
				alignItems: 'center',
				justifyContent: 'center',
				zIndex: zIndex,
				backdropFilter: 'blur(4px)',
				webkitBackdropFilter: 'blur(4px)'
			})
			.append(
				$('<div class="Calendars_event_payment_throbber_box">')
					.css({
						background: 'rgba(100,100,100,0.5)',
						borderRadius: '10%',
						padding: '30px',
						boxShadow: '0 2px 20px rgba(0,0,0,0.15)'
					})
					.append(
						$('<img>').attr('src',
							Q.url('{{Q}}/img/throbbers/loading-2x.gif')
						).css({ width: '48px', height: '48px' })
					)
			)
			.appendTo('body');
		return $throbber;
	},

	/**
	 * Remove the payment throbber overlay.
	 * @method _removePaymentThrobber
	 * @private
	 * @param {jQuery} $throbber The element returned by _showPaymentThrobber
	 */
	_removePaymentThrobber: function ($throbber) {
		if ($throbber && $throbber.length) {
			$throbber.remove();
		}
	},

	_showDonationDialog: function (amount, currency) {
		var tool = this;
		var state = tool.state;
		var cacheKey = Q.Cache.key([
			state.publisherId, state.streamName, "donation"
		].join("."));
		var cache = Q.Cache.session(cacheKey);

		if (cache.get(cacheKey)) {
			return;
		}

		Q.Template.render("Calendars/event/payment", {
			content: tool.text.payment.confirmationDialog.content.interpolate({
				amount: amount + " " + currency
			}),
			button: tool.text.payment.confirmationDialog.button + " "
		}, function (err, html) {
			if (err) {
				return;
			}
			Q.Dialogs.push({
				emoji: '💳',
				className: "Q_dialog_audio",
				title: tool.text.payment.confirmationDialog.title,
				content: html,
				destroyOnClose: true,
				onActivate: function (dialog) {
					$(".Payment-confirmation-button", dialog)
						.on(Q.Pointer.fastclick, function () {
							Q.Dialogs.pop();
							state.payment.isAssetsCustomer = true;
							Q.handle(state.onPaid, tool);
							return false;
						});
				},
				onClose: function () {
					cache.set(cacheKey, 1, true);
				}
			});
		});
	},

	setShow: function () {
		var tool = this;
		var state = tool.state;
		var stream = tool.stream;

		state.show.eventType = !!stream.getAttribute("eventType");
		state.show.going = parseInt(stream.getAttribute('startTime')) * 1000 > Date.now();
		// a full event has a waitlist, which draws nothing while there is room. Everyone logged in can follow its provider
		state.show.waitlist = !!(state.show.going && Users.loggedInUserId() && !state.isAdmin);
		state.show.follow = !!Users.loggedInUserId();
		// an event that runs only if enough people book it says how many have, and when it is decided
		state.show.deal = !!stream.getAttribute('dealState');

		if (state.isAdmin || state.isScreener) {
			state.show.checkin = true;
		}
		if (state.isAdmin) {
			state.show.editWebrtc = true;
			state.show.closeEvent = true;
			state.show.attendance = true;
			if (Q.getObject(["relatedFromTotals", 'Calendars/recurring'], stream)) {
				state.show.adminRecurring = true;
			}
		} else {
			state.show.myqr = !!(stream.participant
				&& stream.participant.getExtra('going') !== 'no');
		}

		state.show.moreInfo = !!stream.getAttribute('eventUrl');
		state.show.registration = !!stream.getAttribute('ticketsUrl');

		// setShow runs on every refresh and overwrites state.show.participants,
		// so decide from the value that was originally configured
		if (state.participantsSetting === undefined) {
			state.participantsSetting = state.show.participants;
		}
		if (state.participantsSetting === false && stream.testReadLevel('participants')) {
			state.show.participants = true;
		} else if (state.participantsSetting === 'publishers') {
			state.show.participants = state.isAdmin;
		} else {
			state.show.participants = false;
		}

		state.show.chat = stream.testReadLevel('messages');

		if (Q.plugins.Travel
		&& Q.getObject("fields.location", stream)
		&& (stream.testWriteLevel(40) || stream.testPermission('Places/location')
		|| stream.getAttribute('Travel/anyoneCanOffer')
		|| (Calendars.Event.askAboutRide && stream.participant
			&& ['yes', 'maybe'].indexOf(stream.participant.getExtra('going')) >= 0))) {
			state.show.location = true;
			state.show.trips = true;
		} else if (!Q.getObject("fields.location", stream)
		|| Q.getObject("event.hideLocationIfNotPaid", Calendars) === true) {
			state.show.location = false;
			state.show.trips = false;
		}

		state.teleconference = stream.getAttribute('teleconference')
			|| stream.getAttribute('livestream');
		if (state.teleconference
		&& (stream.testWriteLevel(40) || stream.testPermission('Media/livestream'))) {
			state.show.teleconference = {
				state: tool.teleconferenceState(),
				// an online event with a room of its own has true here, and one held elsewhere has the link
				remote: typeof state.teleconference === 'string' && !!state.teleconference.matchTypes('url').length
			};
		} else {
			state.show.teleconference = false;
		}

		// An event made with a mode (in person, online or both) has the Calendars/join button, which lets in only the
		// people who booked online and paid. An event made before that keeps the open webrtc button.
		var eventMode = stream.getAttribute('mode');
		state.show.join = !!(eventMode && eventMode !== 'inPerson');
		// The rounds (breakout rooms, speed dating) of an online event draw nothing for a person who has none to see
		state.show.program = state.show.join;
		state.show.presence = state.show.join;
		state.show.webrtc = !!stream.getAttribute('teleconference') && !eventMode;

		// The Games plugin, when this site has it, puts its card on the event: the round that is running, and for
		// the organizer the games to open. The card draws nothing when there is nothing for this person to see.
		state.show.games = !!Q.Tool.defined('Games/host');

		// livestream toggle — visible to all when event has a livestream
		state.show.livestream = !!stream.getAttribute('livestream');

		if (stream.participant && stream.participant.testRoles('registered')) {
			state.show.reminders = !Q.isEmpty(Q.getObject("Event.reminders", Calendars));
		} else {
			state.show.reminders = false;
		}

		state.show.presentation = stream.testWriteLevel(40)
			|| stream.testPermission('Media/presentation');

		if (Q.isEmpty(Calendars.Event.getInterests(stream))) {
			state.show.interests = false;
		}
	},

	updateInterface: function (going, duringRefresh) {
		going = going || "no";
		var tool = this;
		var $te = $(tool.element);

		var previousGoing = $te.attr('data-going');
		if (previousGoing === going) {
			return;
		}

		$te.attr('data-going', going);
		tool._updateRsvpRow();

		tool.$('.Calendars_going [data-going=' + going + ']')
			.addClass('Q_selected')
			.siblings().removeClass('Q_selected');

		if (tool.$goingElement) {
			tool.$goingElement.removeClass("Q_working");
		}

		Q.handle(tool.state.onGoing, tool, [going, tool.stream, tool.participant]);

		if (previousGoing) {
			var extensions = tool.element.querySelector('.Calendars_event_extensions_tool');
			extensions = extensions && Q.Tool.from(extensions, 'Calendars/event/extensions');
			extensions && extensions.refresh();
		}

		if (going === 'no' && !duringRefresh) {
			tool._checkTrips();
		}

		// going changed — show flags may have changed — re-render
		if (!duringRefresh && previousGoing !== undefined) {
			tool.refresh();
		}
	},

	_handleCheckin: function () {
		var tool = this;
		var state = tool.state;

		Calendars.Event.scanEventCheckinQRCodes(tool.stream, function () {
			tool.refreshParticipants({ avatar: this });

			if (!state.isAdmin) {
				return;
			}

			var userId = this.state.userId;
			var className = "Calendars_event_avatar_contextual";

			$(this.element).plugin('Q/contextual', {
				className: className,
				elements: $('<li>'),
				onConstruct: function (contextual) {
					contextual.setAttribute("data-userId", userId);
					Q.Contextual.onShow.set(function ($contextual) {
						if (!$contextual.hasClass(className)
						|| $contextual.attr("data-userId") !== userId) {
							return;
						}
						var $li = $("li", $contextual);
						$li.html('<div class="loading_handleRoles">');
						tool.handleRoles(userId, $li, true);
					});
				}
			});

			this.Q.beforeRemove.set(function () {
				$(this.element).plugin('Q/contextual', 'remove');
			}, 'Calendars_event_avatar_contextual');
		}, tool); // pass the tool — it scopes the Q_working button
	},

	/**
	 * Open the attendance sheet in a dialog, so staff can find someone
	 * by name instead of scanning. Admins only.
	 * @method _openAttendance
	 * @private
	 */
	_openAttendance: function () {
		var tool = this;
		var state = tool.state;

		if (!state.isAdmin) {
			return;
		}

		Calendars.Event.attendanceDialog(
			state.publisherId,
			state.streamName.split('/').pop()
		);
	},

	_setupReminders: function () {
		var tool = this;
		var state = tool.state;
		var userId = Users.loggedInUserId();

		tool.$(".Q_aspect_reminders").on(Q.Pointer.fastclick, function () {
			var $this = $(this);
			$this.addClass("Q_working");

			Streams.Participant.get.force(
				state.publisherId, state.streamName, userId,
				function (err, participant) {
					$this.removeClass("Q_working");
					if (Q.firstErrorMessage(err)) {
						return;
					}

					tool.participant = participant;

					var remindersSaved = participant.getExtra('reminders') || null;
					var remindersConfig = {};

					Q.each(Q.getObject("Event.reminders", Calendars), function (key, value) {
						remindersConfig[key] = value;
						var parts = Q.displayDuration(key * 1000, { hours: true })
							.split(":").map(function (n) { return parseInt(n, 10); });

						if (parts[0] === 0) {
							remindersConfig[key].name = parts[1] + " "
								+ tool.text.event.composer.Minutes;
						} else if (parts[1] === 0) {
							remindersConfig[key].name = parts[0] + " "
								+ (parts[0] === 1
									? tool.text.event.composer.Hour
									: tool.text.event.composer.Hours);
						} else {
							remindersConfig[key].name = parts[0] + " "
								+ tool.text.event.composer.Hours + " "
								+ parts[1] + " " + tool.text.event.composer.Minutes;
						}

						if (remindersSaved === null) {
							remindersConfig[key].checked = value.selected ? "checked" : "";
						} else {
							remindersConfig[key].checked =
								(remindersSaved.includes(parseInt(key))
								|| remindersSaved.includes(key.toString()))
									? "checked" : "";
						}
					});

					Q.Dialogs.push({
						emoji: '⏰',
						title: tool.text.event.tool.SetReminders,
						className: "Calendars_event_reminders",
						template: {
							name: "Calendars/event/reminders",
							fields: {
								text: tool.text.event.tool,
								remindersConfig: remindersConfig
							}
						},
						apply: true,
						onClose: function (dialog) {
							var reminders = [];
							$("input[type=checkbox]", dialog).each(function () {
								if (this.checked) {
									reminders.push($(this).val());
								}
							});
							Q.req("Calendars/reminders", function () {}, {
								method: "post",
								fields: {
									publisherId: state.publisherId,
									eventId: state.streamName.split('/').pop(),
									reminders: reminders
								}
							});
						}
					});
				}
			);
		});
	},

	_setupRecurring: function (eventStream) {
		var tool = this;
		var state = tool.state;

		if (!Q.getObject(["relatedFromTotals", 'Calendars/recurring'], eventStream)) {
			return;
		}

		tool.$(".Calendars_recurring_setting").tool("Calendars/recurring", {
			publisherId: state.publisherId,
			streamName: state.streamName,
			action: "settings",
			onBeforeDialog: function (callback) {
				var recurringTool = this;
				var recurringToolState = this.state;

				Calendars.Recurring.getRecurringData(eventStream, function (data) {
					var userRecurring = Q.getObject("userRecurring", data);
					recurringToolState.period = Q.getObject("eventRecurring.period", data) || [];
					recurringToolState.days = Q.getObject("userRecurring.days", data) || [];
					recurringToolState.startDate = Q.getObject("userRecurring.startDate", data) || [];
					recurringToolState.endDate = Q.getObject("userRecurring.endDate", data) || [];
					recurringToolState.possibleDays = Q.getObject("eventRecurring.days", data) || [];

					state.onGoing.add(function (going) {
						if (going === 'yes' && !userRecurring) {
							Q.handle(recurringTool.openDialog, recurringTool);
						}
					}, tool);

					Q.handle(callback);
				});
			}
		}).activate();

		tool.$(".Calendars_aspect_recurring").tool("Calendars/recurring", {
			publisherId: state.publisherId,
			streamName: state.streamName,
			modToolElement: false,
			action: "admin",
			onBeforeDialog: function (callback) {
				var recurringToolState = this.state;

				Calendars.Recurring.getAvailabilityCategory(eventStream, function (data) {
					if (Streams.isStream(this)) {
						Q.handle(callback, null, [false]);
						return Q.alert(tool.text.event.tool.AvailabilityWarning
							.interpolate({ title: this.fields.title }));
					}

					Calendars.Recurring.getRecurringCategory(eventStream, function (data) {
						if (!Streams.isStream(this)) {
							return;
						}
						var eventRecurring = this.getAllAttributes();
						recurringToolState.period = Q.getObject("period", eventRecurring) || 'weekly';
						recurringToolState.days = Q.getObject("days", eventRecurring) || [];
						recurringToolState.startDate = Q.getObject("startDate", eventRecurring) || [];
						recurringToolState.endDate = Q.getObject("endDate", eventRecurring) || [];
						Q.handle(callback);
					});
				});
			}
		}).activate();
	},

	_setupCloseEvent: function () {
		var tool = this;
		var state = tool.state;

		tool.$(".Calendars_aspect_close").on(Q.Pointer.fastclick, function () {
			var $this = $(this);
			$this.addClass("Q_working");

			Streams.get(
				tool.stream.fields.publisherId,
				tool.stream.fields.name,
				function (err, stream, extra) {
					$this.removeClass("Q_working");
					if (Q.firstErrorMessage(err)) {
						return;
					}

					var participants = 0;
					Q.each(extra && extra.participants, function (userId, participant) {
						if (participant.state !== 'participating'
						|| userId === tool.stream.fields.publisherId) {
							return;
						}
						++participants;
					});

					if (participants) {
						var text = tool.closeEventConfirm.text.Cancel + "<br>";
						text += participants > 1
							? tool.closeEventConfirm.text.Participants
								.interpolate({ count: participants })
							: tool.closeEventConfirm.text.Participant;

						return Q.confirm(text, function (choice) {
							if (choice) {
								tool._closeEvent();
							}
						}, { title: tool.text.event.tool.CloseEvent.button });
					}

					tool._closeEvent();
				},
				{ participants: 1000 }
			);

			return false;
		});
	},

	_closeEvent: function (stopRecurring) {
		var tool = this;
		var state = tool.state;

		Calendars.Event.removeFromCalendar(
			state.publisherId, state.streamName.split('/').pop()
		);

		if (stopRecurring === undefined && !Q.isEmpty(state.eventRecurring)) {
			return Q.confirm(
				tool.closeEventConfirm.text.Recurring,
				function (choice) { tool._closeEvent(choice); },
				{ title: tool.text.event.tool.CloseEvent.button }
			);
		}

		Q.req('Calendars/event', '', function (err, response) {
			var msg = Q.firstErrorMessage(err, response && response.errors);
			if (msg) {
				Q.alert(msg, { title: "Sorry" });
			}
		}, {
			method: 'delete',
			fields: {
				publisherId: tool.stream.fields.publisherId,
				streamName: tool.stream.fields.name,
				stopRecurring: stopRecurring ? 1 : 0
			}
		});
	},

	/**
	 * The words for the people and animals a customer registers: "Kid", "Kids" and "Add Kids" when the
	 * labels have one kind, and the general words ("guests") when they have several. The words come from the
	 * labels for this event. Other stream types, and an event whose labels did not load, use the app's text.
	 * @method relatedParticipantWords
	 * @param {String} streamType
	 * @return {Object} {single, multiple, add}
	 */
	relatedParticipantWords: function (streamType) {
		var tool = this;
		var text = Q.getObject("relatedParticipants", tool.text) || {};
		var fromApp = Q.getObject([streamType], tool.appTextRelatedParticipants) || {};
		var kinds = streamType === "Calendars/relatedParticipant" ? tool.relatedParticipantKinds : null;
		var keys = kinds ? Object.keys(kinds) : [];
		if (keys.length === 1) {
			var label = kinds[keys[0]];
			return {
				single: Q.Calendars.lowerFirst(label.singular),
				multiple: Q.Calendars.lowerFirst(label.plural),
				add: text.AddOne ? text.AddOne.interpolate({singular: label.singular}) : null
			};
		}
		return {
			single: fromApp.single || Q.getObject("Generic.Single", text),
			multiple: fromApp.multiple || Q.getObject("Generic.Multiple", text) || text.Plural,
			add: fromApp.add || Q.getObject("Generic.Add", text)
		};
	},

	_setupRelatedParticipants: function (stream) {
		var tool = this;
		var state = tool.state;
		var isAdmin = state.isAdmin;
		var userId = Users.loggedInUserId();

		tool.$(".Streams_aspect_relatedParticipants").each(function () {
			var $this = $(this);
			var streamType = $this.attr('data-streamType');

			$this.on(Q.Pointer.fastclick, tool.addRelatedParticipants.bind(tool));

			$(".Calendars_info_content", $this).tool("Streams/related", {
				stream: stream,
				relationType: streamType,
				editable: false,
				mode: "participant",
				closeable: false,
				realtime: true,
				sortable: false,
				relatedOptions: { withParticipant: false },
				beforeRenderPreview: function (data, element) {
					if (!isAdmin && data.publisherId !== userId) {
						return false;
					}
				},
				onRefresh: function () {
					var TypeDisplayPlural = tool.relatedParticipantWords(streamType).multiple;
					var className = "Calendars_event_relatedParticipants_empty";
					if ($(".Streams_preview_tool", this.element).length) {
						$("." + className, this.element).remove();
					} else {
						this.element.innerHTML = '<div class="' + className + '">'
							+ tool.text.event.tool.YouHaveNotRegisteredAnyIncluded
								.interpolate({ TypeDisplayPlural: TypeDisplayPlural })
							+ '</div>';
					}
				}
			}).activate(function () {
				state.relatedParticipants.participants[streamType]['relatedTool'] = this;
			});
		});
	},

	checkRelatedParticipants: function (checkStreamType) {
		var tool = this;
		var result = true;

		checkStreamType = checkStreamType
			|| tool.stream.getAttribute("requiredParticipants");
		if (!checkStreamType && !tool.relatedParticipantDropOff) {
			return result;
		}
		if (typeof checkStreamType === "string") {
			checkStreamType = [checkStreamType];
		}
		if (tool.relatedParticipantDropOff) {
			// nobody can be dropped off without being registered
			checkStreamType = (checkStreamType || []).concat(["Calendars/relatedParticipant"]);
		}

		Q.each(tool.state.relatedParticipants.participants, function (streamType, data) {
			if (checkStreamType && !checkStreamType.includes(streamType)) {
				return;
			}
			var relatedTool = Q.getObject("relatedTool", data);
			if (!relatedTool) {
				console.warn(streamType + " relation required, but related tool empty");
				return;
			}
			// related participants picked in the reservation dialog are related when the reservation is saved
			var picked = (tool.state.relatedParticipantsSelected || []).filter(function (r) {
				return r.streamType === streamType;
			});
			if (!picked.length && Q.isEmpty(tool.getMyRelations(relatedTool))) {
				result = false;
			}
		});

		return result;
	},

	getMyRelations: function (relatedTool) {
		var userId = Users.loggedInUserId();
		var res = [];
		relatedTool.$(".Streams_preview_tool").each(function () {
			var preview = Q.Tool.from(this, "Streams/preview");
			if (Q.getObject("state.publisherId", preview) === userId) {
				res.push(preview.state);
			}
		});
		return res;
	},

	alreadyRelated: function (relatedTool, publisherId, streamName) {
		var found = false;
		Q.each(this.getMyRelations(relatedTool), function (i, s) {
			if (s.publisherId === publisherId && s.streamName === streamName) {
				found = true;
			}
		});
		return found;
	},

	addRelatedParticipants: function (options) {
		var tool = this;
		var state = tool.state;
		// a click handler passes the event, which has no options
		options = Q.isPlainObject(options) ? options : {};
		var going = $(tool.element).attr('data-going');
		var toolText = tool.text.event.tool;
		var creditsAmount = Q.getObject("payment.credits", state) || 0;
		var requiredParticipantsList = tool.stream.getAttribute("requiredParticipants");
		if (Q.isArrayLike(requiredParticipantsList)) {
			// name the types by the words of the labels, not by their stream types
			requiredParticipantsList = requiredParticipantsList.map(function (type) {
				return tool.relatedParticipantWords(type).multiple || type;
			});
		}

		Q.each(state.relatedParticipants.participants, function (streamType, data) {
			var relatedTool = Q.getObject("relatedTool", data);
			if (!relatedTool) {
				return console.warn(streamType + " relation required, but related tool empty");
			}

			var categoryPublisherId = data.publisherId || Users.loggedInUserId();
			var categoryStreamName = data.streamName;
			var categoryRelationType = data.relationType;
			var words = tool.relatedParticipantWords(streamType);
			var TypeDisplayPlural = words.multiple;
			var SelectIncludesToAdd = toolText.SelectIncludesToAdd
				.interpolate({ TypeDisplayPlural: TypeDisplayPlural });
			var AddParticipants = words.add || toolText.AddParticipants;
			var warning = null;
			if (requiredParticipantsList) {
				warning = toolText.RequiredRelatedParticipants
					.interpolate({ requiredParticipantsList: requiredParticipantsList.join(", ") });
			}

			Q.Dialogs.push({
				emoji: '🎟️',
				title: going === 'yes' ? toolText.ManageReservation : toolText.MakeReservation,
				className: "Calendars_event_relatedParticipants",
				template: {
					name: "Calendars/event/AddParticipants",
					fields: {
						text: tool.text,
						AddParticipants: AddParticipants,
						SelectIncludesToAdd: SelectIncludesToAdd,
						Proceed: going === 'yes' ? toolText.MakeChanges : toolText.Proceed,
						showMath: state.relatedParticipants.showMath,
						currency: state.relatedParticipants.currency,
						warning: warning
					}
				},
				onActivate: function (dialog) {
					tool._activateRelatedParticipantsDialog(
						dialog, going, streamType, relatedTool,
						categoryPublisherId, categoryStreamName,
						categoryRelationType, creditsAmount,
						requiredParticipantsList, options
					);
				},
				onClose: function () {
					// Proceed has already called back, with true
					if (!options.proceeded) {
						Q.handle(options.callback, null, [false]);
					}
				}
			});
		});
	},

	/**
	 * Fill the reservation dialog: the customer's related participants to tick, what the places will cost, and what
	 * the buttons do. Related participants already on a booking that is paid for stay ticked. Proceed saves
	 * the choice: when the customer is already going it adds the new related participants to the booking and charges
	 * for them, and otherwise it makes the reservation with them.
	 * @method _activateRelatedParticipantsDialog
	 * @private
	 */
	_activateRelatedParticipantsDialog: function (
		dialog, going, streamType, relatedTool,
		categoryPublisherId, categoryStreamName,
		categoryRelationType, creditsAmount,
		requiredParticipantsList, options
	) {
		var tool = this;
		var state = tool.state;
		var text = tool.text;
		var $content = $('.Q_dialog_content', dialog);
		var $host = $('.Streams_related_participant', $content);
		var $rows = $('.Streams_related_participant_summary tbody', $content);
		var $total = $('.Streams_related_participant_summary .summary', $content);
		var $proceed = $('button[name=proceed]', $content);
		var $cancel = $('button[name=cancel]', $content);
		var currency = state.relatedParticipants.currency || 'credits';

		var initial = [];
		Q.each(tool.getMyRelations(relatedTool), function (i, s) {
			initial.push(s.streamName);
		});
		var locked = going === 'yes' ? initial : [];

		function summarize(selected) {
			var total = 0;
			var addRow = function (name, amount) {
				var $tr = $('<tr></tr>').appendTo($rows);
				$('<td></td>').text(name).appendTo($tr);
				$('<td class="currency"></td>').text(amount).appendTo($tr);
				total += amount;
			};
			$rows.empty();
			// on a drop-off the customer leaves them, so there is no place of their own to pay for
			if (going !== 'yes' && creditsAmount && !tool.relatedParticipantDropOff) {
				addRow(Q.getObject("relatedParticipants.YourPlace", text), creditsAmount);
			}
			Q.each(selected, function (i, c) {
				if (locked.indexOf(c.streamName) < 0 && creditsAmount) {
					// a kind can cost half a place, or nothing
					var factor = Q.getObject([c.kind, 'priceFactor'], tool.relatedParticipantKinds);
					factor = (factor === undefined || factor === null) ? 1 : factor;
					addRow(c.title, Math.round(creditsAmount * factor * 100) / 100);
				}
			});
			$total.text(total + ' ' + currency);
			// nothing to book on a drop-off until one is chosen
			if (going !== 'yes') {
				$proceed.prop('disabled', !!tool.relatedParticipantDropOff && !selected.length);
			}
			var names = selected.map(function (c) { return c.streamName; });
			var modified = names.length !== initial.length || names.some(function (n) {
				return initial.indexOf(n) < 0;
			});
			$content.attr('data-relatedParticipantsModified', modified ? 'true' : 'false');
			return names;
		}
		summarize([]);

		var picker = null;
		$host.tool('Calendars/relatedParticipants', {
			publisherId: state.publisherId,
			streamName: state.streamName,
			streamType: streamType,
			selected: initial,
			locked: locked,
			onChange: function (selected) {
				summarize(selected);
			}
		}).activate(function () {
			picker = this;
			summarize(picker.getSelected());
		});

		$proceed.on(Q.Pointer.fastclick, function () {
			var selected = picker ? picker.getSelected() : [];
			state.relatedParticipantsSelected = selected;
			options.proceeded = true;
			Q.Dialogs.pop();
			if (options.callback) {
				return Q.handle(options.callback, null, [true]);
			}
			if (going === 'yes') {
				tool._saveGoing('yes').catch(function () {});
			} else {
				tool.going('yes');
			}
		});
		$cancel.on(Q.Pointer.fastclick, function () {
			Q.Dialogs.pop();
			if (going === 'yes') {
				tool.going('no');
			}
		});
	},

	_checkTrips: function () {
		var tool = this;
		var $tripsDiv = tool.$('.Calendars_info > .Travel_aspect_trips');
		var $tripsTool = $tripsDiv.length
			? $(".Travel_trips_tool", $tripsDiv) : null;

		if (!$tripsTool || !$tripsTool.length) {
			return;
		}

		var tripsTool = Q.Tool.from($tripsTool, "Travel/trips");
		if (!tripsTool) {
			return;
		}
		var tripsState = tripsTool.state;
		if (!tripsState.driverTripTo && !tripsState.driverTripFrom) {
			return;
		}

		Q.each([tripsState.driverTripTo, tripsState.driverTripFrom], function (i, tripInfo) {
			if (typeof tripInfo !== 'object' || !tripInfo.publisherId) {
				return;
			}

			var confirmText = tool.closeEventConfirm.trip.Cancel.interpolate({
				tripDirection: tripInfo.type === "Travel/to"
					? tool.closeEventConfirm.directions.TO
					: tool.closeEventConfirm.directions.FROM
			});

			var participants = tripInfo.participants
				? Object.keys(tripInfo.participants) : [];
			var driverIndex = participants.indexOf(tripInfo.publisherId);
			if (driverIndex >= 0) {
				participants.splice(driverIndex, 1);
			}

			if (participants.length) {
				confirmText += " " + tool.closeEventConfirm.trip.Passengers
					.interpolate({ passengerCount: participants.length });
			}

			Q.confirm(confirmText, function (choice) {
				if (choice) {
					Q.plugins.Travel.Trip.discontinue(
						tripInfo.publisherId, tripInfo.streamName
					);
				}
			}, { title: tool.closeEventConfirm.trip.Title });
		});
	},

	handleRoles: function (userId, element, replace) {
		var state = this.state;
		if (!state.isAdmin) {
			return;
		}

		Q.req("Calendars/event", ["roles", "paid"], function (err, response) {
			if (Q.firstErrorMessage(err, response && response.errors)) {
				return;
			}

			var options = {
				roles: ['rejected', 'requested', 'registered']
			};
			if (Q.getObject("payment.type", state) === 'required') {
				options.paymentRequired = true;
				options.paid = ['no', 'refunded', 'reserved', 'fully'];
			}

			Q.Template.render('Calendars/event/roles', options, function (err, html) {
				if (err) {
					return;
				}

				var $html = $(html);

				Q.each(response.slots.roles, function () {
					$("[data-role=" + this + "]", $html).addClass('Q_selected');
				});

				$("[data-role]", $html).on(Q.Pointer.fastclick, function () {
					var $this = $(this);
					$this.addClass('Q_working');
					Q.req("Calendars/event", ["roles"], function (err, response) {
						$this.removeClass('Q_working');
						if (Q.firstErrorMessage(err, response && response.errors)) {
							return;
						}
						if (response.slots.roles) {
							$this.addClass('Q_selected')
								.siblings().removeClass('Q_selected');
						}
					}, {
						method: "PUT",
						fields: {
							publisherId: state.publisherId,
							streamName: state.streamName,
							userId: userId,
							role: $this.attr("data-role")
						}
					});
				});

				$("[data-paid=" + response.slots.paid + "]", $html)
					.addClass('Q_selected');

				$("[data-paid]", $html).on(Q.Pointer.fastclick, function () {
					var $this = $(this);
					$this.addClass('Q_working');
					Q.req("Calendars/event", ["paid"], function (err, response) {
						$this.removeClass('Q_working');
						if (Q.firstErrorMessage(err, response && response.errors)) {
							return;
						}
						if (response.slots.paid) {
							$this.addClass('Q_selected')
								.siblings().removeClass('Q_selected');
						}
					}, {
						method: "PUT",
						fields: {
							publisherId: state.publisherId,
							streamName: state.streamName,
							userId: userId,
							paid: $this.attr("data-paid")
						}
					});
				});

				if (replace) {
					$(element).html($html);
				} else {
					$(element).append($html);
				}
			});
		}, {
			fields: {
				publisherId: state.publisherId,
				streamName: state.streamName,
				userId: userId
			}
		});
	},

	Q: {
		beforeRemove: function () {
			$(this.element).off('.Calendars_event');
		}
	}
});

Q.Template.set('Calendars/event/tool',
	'<div class="Calendars_event_curtain">' +
	'  <div class="Q_tool Streams_preview_tool Streams_image_preview_tool Streams_internal_preview"' +
	'    {{#if icon}} data-icon-src="{{icon}}"{{/if}}' +
	'    data-streams-preview=\'{"publisherId":"{{stream.fields.publisherId}}","streamName":"{{stream.fields.name}}", "cacheBust": false, "closeable": false, "imagepicker": {"cacheBust": false, "showSize": "1000x", "save": "Calendars/event", "saveSizeName": "Calendars/event"}}\'>' +
	'  </div>' +
	'</div>' +
	'{{#if show.hosts}}' +
	'  <div class="Calendars_event_hosts">' +
	'    {{{tool "Users/avatar" icon=1000 userId=stream.fields.publisherId className="Calendars_event_publisher" templates-contents-name="Calendars/event/hosts/avatar/contents"}}}' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.follow}}' +
	'  <div class="Calendars_event_follow">{{{tool "Calendars/follow" publisherId=stream.fields.publisherId streamName=stream.fields.name}}}</div>' +
	'{{/if}}' +
	'{{#if show.participants}}' +
	'  <div class="Calendars_event_participants"></div>' +
	'{{/if}}' +
	'{{#if show.deal}}' +
	'  <div class="Calendars_event_deal">{{{tool "Calendars/deal" publisherId=stream.fields.publisherId streamName=stream.fields.name}}}</div>' +
	'{{/if}}' +
	'{{#if show.join}}' +
	'  <div class="Calendars_event_join">{{{tool "Calendars/join" publisherId=stream.fields.publisherId streamName=stream.fields.name}}}</div>' +
	'{{/if}}' +
	'{{#if show.program}}' +
	'  <div class="Calendars_event_program">{{{tool "Calendars/program" publisherId=stream.fields.publisherId streamName=stream.fields.name}}}</div>' +
	'{{/if}}' +
	'{{#if show.presence}}' +
	'  <div class="Calendars_event_presence">{{{tool "Calendars/presence" publisherId=stream.fields.publisherId streamName=stream.fields.name}}}</div>' +
	'{{/if}}' +
	'{{#if show.games}}' +
	'  <div class="Calendars_event_games">{{{tool "Games/host" publisherId=stream.fields.publisherId hostStreamName=stream.fields.name}}}</div>' +
	'{{/if}}' +
	'{{#if show.waitlist}}' +
	'  <div class="Calendars_event_waitlist">{{{tool "Calendars/waitlist" publisherId=stream.fields.publisherId streamName=stream.fields.name}}}</div>' +
	'{{/if}}' +
	'{{#if show.going}}' +
	'  <div class="Q_big_prompt Calendars_going_prompt">' +
	'    {{text.event.tool.AreYouIn}}' +
	'    <span class="Calendars_going">' +
	'      <span data-going="no" class="Calendars_no">{{text.event.tool.No}}</span>' +
	'      <span data-going="maybe" class="Calendars_maybe">{{text.event.tool.Maybe}}</span>' +
	'      <span data-going="yes" class="Calendars_yes">{{text.event.tool.Yes}}</span>' +
	'    </span>' +
	'  </div>' +
	'{{#if askRsvpMessage}}' +
	'  <div class="Calendars_rsvpMessage" hidden>' +
	'    <span class="Calendars_rsvpMessage_text"></span>' +
	'    <button type="button" class="Q_button Calendars_rsvpMessage_edit"></button>' +
	'  </div>' +
	'{{/if}}' +
	'{{/if}}' +
	'<div class="Calendars_info">' +
	'{{#if show.presentation}}' +
	'  <div class="Q_button Streams_aspect_presentation" data-invoke="presentation">' +
	'    <div class="Calendars_info_icon"><i class="qp-calendars-teleconference"></i></div>' +
	'    <div class="Calendars_info_content">{{text.event.tool.Presentation}}</div>' +
	'    <div class="Calendars_info_unseen" data-state="waiting"></div>' +
	'  </div>' +
	'{{/if}}' +
	'{{> Media/event/webrtc}}' +
	'{{#if show.chat}}' +
	'  <div class="Q_button Streams_aspect_chats" data-invoke="chat">' +
	'    <div class="Calendars_info_icon"><i class="qp-calendars-conversations"></i></div>' +
	'    <div class="Calendars_info_content">{{text.event.tool.Conversation}}</div>' +
	'    <div class="Calendars_info_unseen" data-state="waiting"></div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.moreInfo}}' +
	'  <div class="Q_button Streams_aspect_info" data-invoke="moreInfo">' +
	'    <div class="Calendars_info_icon"><i class="qp-calendars-about"></i></div>' +
	'    <div class="Calendars_info_content">{{text.event.tool.MoreInfo}}</div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.registration}}' +
	'  <div class="Q_button Streams_aspect_registration" data-invoke="registration">' +
	'    <div class="Calendars_info_icon"><i class="qp-calendars-events"></i></div>' +
	'    <div class="Calendars_info_content">{{text.event.tool.Registration}}</div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.promote}}' +
	'  <div class="Q_button Streams_aspect_promote" data-invoke="promote">' +
	'    <div class="Calendars_info_icon"><i class="qp-calendars-promote"></i></div>' +
	'    <div class="Calendars_info_content">{{text.event.tool.Promote}}</div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.myqr}}' +
	'  <div class="Q_button Calendars_aspect_myqr" data-invoke="myqr">' +
	'    <div class="Calendars_info_icon"><i class="qp-communities-qrcode"></i></div>' +
	'    <div class="Calendars_info_content">{{text.event.tool.Myqr}}</div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.trips}}' +
	'  <div class="Q_button Travel_aspect_trips">' +
	'    <div class="Calendars_info_buttons">{{{tool "Travel/trips" publisherId=stream.fields.publisherId streamName=stream.fields.name}}}</div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.time}}' +
	'  <div class="Q_button Q_aspect_when" data-invoke="time">' +
	'    <div class="Calendars_info_icon"><i class="qp-calendars-time"></i></div>' +
	'    <div class="Calendars_info_content">' +
	'      {{{tool "Q/timestamp" "start" capitalized=true relative=false time=startTime}}}' +
	'      {{#if endTime}}, {{text.event.composer.Ending}} <div class="Calendars_event_endTime"></div>{{/if}}' +
	'    </div>' +
	'    <div class="Calendars_recurring_setting"></div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.reminders}}' +
	'  <div class="Q_button Q_aspect_reminders" data-invoke="reminders">' +
	'    <div class="Calendars_info_icon"><i class="qp-calendars-alarm"></i></div>' +
	'    <div class="Calendars_info_content">{{text.event.tool.Reminders}}</div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.location}}' +
	'  <div class="Q_button Q_aspect_where" data-invoke="local">' +
	'    <div class="Calendars_info_icon"><i class="qp-calendars-locations"></i></div>' +
	'    <div class="Calendars_info_content">' +
	'      <div class="Calendars_location_venue" data-redundant={{venueRedundant}}>{{location.venue}}</div>' +
	'      <div class="Calendars_location_address">{{location.address}}</div>' +
	'      <div class="Calendars_location_area">{{location.area.title}}</div>' +
	'    </div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.location}}{{#if parkingUrl}}' +
	'  <a class="Q_button Calendars_aspect_parking" href="{{parkingUrl}}" target="_blank" rel="noopener noreferrer">' +
	'    <div class="Calendars_info_icon">🅿️</div>' +
	'    <div class="Calendars_info_content">{{text.event.tool.NearbyParking}}</div>' +
	'  </a>' +
	'{{/if}}{{/if}}' +
	'{{> Media/event/livestream}}' +
	'{{#if show.interests}}' +
	'  <div class="Q_button Streams_aspect_interests" data-invoke="interests">' +
	'    <div class="Calendars_info_icon"><i class="qp-calendars-interests"></i></div>' +
	'    <div class="Calendars_info_content">' +
	'      {{#each interestTitles}}{{this}}<br />{{/each}}' +
	'    </div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if relatedParticipants}}' +
	'  {{#each relatedParticipants}}' +
	'  <div class="Q_button Streams_aspect_relatedParticipants" data-streamType="{{@key}}" data-categoryInfo="{{{json this}}}">' +
	'    <div class="Calendars_info_icon"><i class="qp-calendars-{{#replace "/" "-"}}{{@key}}{{/replace}}"></i></div>' +
	'    <div class="Calendars_info_content"></div>' +
	'  </div>' +
	'  {{/each}}' +
	'{{/if}}' +
	'{{#if show.eventType}}' +
	'  <div class="Q_button Calendars_aspect_eventType" data-invoke="eventType">' +
	'    <div class="Calendars_info_icon"><i class="qp-calendars-events"></i></div>' +
	'    <div class="Calendars_info_content"></div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.adminRecurring}}' +
	'  <div class="Q_button Calendars_aspect_recurring Calendars_aspect_admin">' +
	'    <div class="Calendars_info_icon"><i class="Calendars_composer_recurring_admin"></i></div>' +
	'    <div class="Calendars_info_content">{{text.event.tool.RecurringAdmin}}</div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.checkin}}' +
	'  <div class="Q_button Calendars_aspect_checkin Calendars_aspect_admin" data-invoke="checkin">' +
	'    <div class="Calendars_info_icon"><i class="qp-communities-qrcode"></i></div>' +
	'    <div class="Calendars_info_content">{{text.event.tool.Checkin}}</div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.attendance}}' +
	'  <div class="Q_button Calendars_aspect_attendance Calendars_aspect_admin" data-invoke="attendance">' +
	'    <div class="Calendars_info_icon"><i class="qp-calendars-events"></i></div>' +
	'    <div class="Calendars_info_content">{{text.attendance.Title}}</div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.closeEvent}}' +
	'  <div class="Q_button Calendars_aspect_close Calendars_aspect_admin" data-invoke="close">' +
	'    <div class="Calendars_info_icon"><img alt="Close Event" src=\'{{toUrl "Q/plugins/Calendars/img/white/close.png"}}\'></div>' +
	'    <div class="Calendars_info_content">{{text.event.tool.CloseEvent.button}}</div>' +
	'  </div>' +
	'{{/if}}' +
	'{{#if show.openTo}}' +
	'  <div class="Calendars_participants_info">{{text.event.tool.OpenTo}} {{peopleMin}} - {{peopleMax}} {{labelTitles}}</div>' +
	'{{/if}}' +
	'  <div class="Calendars_participants_info Calendars_payment" style="display: none">' +
	'    <div class="Calendars_info_content Calendars_payment_info">{{payment.content}}</div>' +
	'  </div>' +
	'  <div class="Calendars_event_extensions"></div>' +
	'  <div class="Calendars_event_edit"></div>' +
	'  <div class="Calendars_event_title">' +
	'    <div class="Calendars_event_title_label">{{text.event.tool.TitleOfEvent}}</div>' +
	'    {{{tool "Streams/inplace" "title" field="title" inplaceType="text" inplace-placeholder="Title of event or activity" inplace-selectOnEdit=true publisherId=stream.fields.publisherId streamName=stream.fields.name}}}' +
	'  </div>' +
	'  <div class="Calendars_variable_height Calendars_event_description">' +
	'    {{{tool "Streams/inplace" "content" inplaceType="textarea" inplace-placeholder="Enter a description of this event or activity" inplace-selectOnEdit=false publisherId=stream.fields.publisherId streamName=stream.fields.name}}}' +
	'  </div>' +
	'</div>',
	{ partials: ['Media/event/webrtc', 'Media/event/livestream'] }
);

Q.Template.set('Calendars/event/AddParticipants',
	'<h3>{{text.event.tool.YouReservingPlace}}</h3>' +
	'<h3>{{SelectIncludesToAdd}}</h3>' +
	'{{#if warning}}<div class="Streams_related_participant_warning">{{warning}}</div>{{/if}}' +
	'<div class="Streams_related_participant"></div>' +
	'<table class="Streams_related_participant_summary" data-showMath="{{showMath}}">' +
	'  <thead><tr><th>{{text.event.tool.Name}}</th><th class="currency">{{currency}}</th></tr></thead>' +
	'  <tbody></tbody>' +
	'  <tfoot><tr><td>{{text.event.tool.Total}}</td><td class="summary"></td></tr></tfoot>' +
	'</table>' +
	'<button class="Q_button" name="AddParticipants">{{AddParticipants}}</button>' +
	'<button class="Q_button" name="proceed">{{Proceed}}</button>' +
	'<button class="Q_button" name="cancel">{{text.event.tool.CancelReservation}}</button>'
);

Q.Template.set('Calendars/event/payment',
	'<div class="Q_big_prompt" style="text-align: center">' +
	'  <div class="Payment-confirmation-content">{{content}}</div><br>' +
	'  <a class="Q_button Payment-confirmation-button">{{button}}</a>' +
	'</div>'
);

Q.Template.set('Calendars/event/reminders',
	'<h2>{{text.RemindersLabel}}</h2>' +
	'{{#each remindersConfig}}' +
	'  <label><input type="checkbox" {{this.checked}} value="{{@key}}">{{this.name}}</label>' +
	'{{/each}}'
);

Q.Template.set('Calendars/event/roles',
	'<div class="Calendars_event_roles">' +
	'  <h2>Roles management</h2>' +
	'  {{#each roles}}<div data-role="{{this}}">{{this}}</div>{{/each}}' +
	'</div>' +
	'{{#if paymentRequired}}' +
	'<div class="Calendars_event_paid">' +
	'  <h2>Paid management</h2>' +
	'  {{#each paid}}<div data-paid="{{this}}">{{this}}</div>{{/each}}' +
	'</div>' +
	'{{/if}}'
);

// Empty fallbacks for Media partials used by Calendars/event/tool.
// If Media plugin is loaded, its Q.Template.set calls will have
// already placed the real content and these are no-ops.
// If Media isn't loaded, empty strings prevent Q.Template.load
// from trying to fetch from the server, and the {{#if show.*}}
// guards inside the partials would render nothing anyway.
Q.each(['Media/event/webrtc', 'Media/event/livestream'], function (i, name) {
	var n = Q.normalize.memoized(name);
	if (!(n in Q.Template.collection)) {
		Q.Template.collection[n] = '';
	}
});

})(Q, Q.jQuery, window);
