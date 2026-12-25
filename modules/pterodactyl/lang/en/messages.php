<?php

return [
  'optionstypes' => [
    'location_id' => 'Location ID Pterodactyl',
    'dedicated_ip' => 'Pterodactyl Dedicated IP',
  ],
    'http_connection_warning' => 'This panel is reached over HTTP, the connection is not encrypted. Install a certificate on the panel and set its HTTPS port, then remove http:// from its address and the ":key" metadata from the server.',
    'https_unavailable' => 'This panel does not answer over HTTPS on this port. Check the port, or enter the address with http:// if the panel has no certificate.',
];
