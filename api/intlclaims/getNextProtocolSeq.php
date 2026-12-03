<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/intlclaims/IntlClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $next = (new IntlClaimService($conn))->getNextProtocolSeq();
    return apiResponse(200, 'A következő jegyzőkönyv futó sorszám lekérve.', $next);
});
