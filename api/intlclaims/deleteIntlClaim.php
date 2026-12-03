<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/intlclaims/IntlClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $intlClaimId = $_GET['id'] ?? null;
    if ($intlClaimId === null) {
        $body = apiJsonBody();
        $intlClaimId = $body['intlClaimId'] ?? null;
    }
    if ($intlClaimId === null) {
        throw new InvalidArgumentException('Hiányzó intlClaimId.');
    }
    return apiResponse(200, 'Nemzetközi kárügy törölve.', (new IntlClaimService($conn))->delete($intlClaimId, $user->userId ?? null));
});
