<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/claims/ClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $body = apiJsonBody();
    $claimId = $body['claimId'] ?? null;
    $recoveryId = $body['recoveryId'] ?? null;
    if ($claimId === null || $recoveryId === null) {
        throw new InvalidArgumentException('Hiányzó claimId vagy recoveryId.');
    }
    return apiResponse(200, 'Továbbterhelés törölve.', (new ClaimService($conn))->deleteRecovery($claimId, $recoveryId, $user->userId ?? null));
});
