<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/claims/ClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $claimId = $_GET['id'] ?? null;
    if ($claimId === null) {
        $body = apiJsonBody();
        $claimId = $body['claimId'] ?? null;
    }
    if ($claimId === null) {
        throw new InvalidArgumentException('Hiányzó claimId.');
    }
    return apiResponse(200, 'Kárügy törölve.', (new ClaimService($conn))->delete($claimId, $user->userId ?? null));
});
