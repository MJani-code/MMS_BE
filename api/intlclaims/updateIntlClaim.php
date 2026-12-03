<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/intlclaims/IntlClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $body = apiJsonBody();
    $intlClaimId = $body['intlClaimId'] ?? $_GET['id'] ?? null;
    unset($body['intlClaimId']);
    if ($intlClaimId === null) {
        throw new InvalidArgumentException('Hiányzó intlClaimId.');
    }
    $claim = (new IntlClaimService($conn))->update($intlClaimId, $body, $user->userId ?? null);
    return apiResponse(200, 'Nemzetközi kárügy frissítve.', $claim);
});
