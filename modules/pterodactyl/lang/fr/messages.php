<?php

/*
 * This file is part of the CLIENTXCMS project.
 * This file is the property of the CLIENTXCMS association. Any unauthorized use, reproduction, or download is prohibited.
 * For more information, please consult our support: clientxcms.com/client/support.
 * Year: 2024
 */
return [
    'optionstypes' => [
        'location_id' => 'Location ID Pterodactyl',
        'dedicated_ip' => 'IP dédiée Pterodactyl',
    ],
    'http_connection_warning' => 'Ce panel est joint en HTTP, la connexion n\'est pas chiffrée. Installez un certificat sur le panel et indiquez son port HTTPS, puis retirez http:// de son adresse et la métadonnée « :key » du serveur.',
    'https_unavailable' => 'Ce panel ne répond pas en HTTPS sur ce port. Vérifiez le port, ou saisissez l\'adresse avec http:// si le panel n\'a pas de certificat.',
];
