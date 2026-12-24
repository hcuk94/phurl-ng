<?php
// The historical unauthenticated HTTP GeoIP download is retired.
http_response_code(410);
exit("Legacy GeoIP download is unavailable.");
