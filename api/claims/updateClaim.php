<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/claims/ClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $body = apiJsonBody();
    $claimId = $body['claimId'] ?? $_GET['id'] ?? null;
    unset($body['claimId']);
    if ($claimId === null) {
        throw new InvalidArgumentException('Hiányzó claimId.');
    }
    $claim = (new ClaimService($conn))->update($claimId, $body, $user->userId ?? null);
    return apiResponse(200, 'Kárügy frissítve.', $claim);
});
