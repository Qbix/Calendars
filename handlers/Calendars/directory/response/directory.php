<?php

/**
 * Search the services, or the providers. The filtering is done here, on the server.
 * @param {array} $_REQUEST See Calendars_Directory::search(): q, interest, category, latitude and longitude with
 *  meters, inPersonOnly, minRating, minPrice, maxPrice, free, inDemand, sort, view, offset, limit, facets
 * @return {array} view, items, total, offset, limit, and facets when asked
 */
function Calendars_directory_response_directory($params)
{
	return Calendars_Directory::search(Calendars_Directory::optionsFromRequest($_REQUEST));
}
