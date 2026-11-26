<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/claims/ClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $body = apiJsonBody();
    $claimId = $body['claimId'] ?? null;
    unset($body['claimId']);
    if ($claimId === null) {
        throw new InvalidArgumentException('Hiányzó claimId.');
    }
    $recovery = (new ClaimService($conn))->createRecovery($claimId, $body, $user->userId ?? null);
    return apiResponse(201, 'Továbbterhelés létrehozva.', $recovery);
});
