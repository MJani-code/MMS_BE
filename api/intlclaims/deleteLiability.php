<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/intlclaims/IntlClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $body = apiJsonBody();
    $intlClaimId = $body['intlClaimId'] ?? null;
    $liabilityId = $body['liabilityId'] ?? null;
    if ($intlClaimId === null || $liabilityId === null) {
        throw new InvalidArgumentException('Hiányzó intlClaimId vagy liabilityId.');
    }
    return apiResponse(200, 'Felelős fél törölve.', (new IntlClaimService($conn))->deleteLiability($intlClaimId, $liabilityId, $user->userId ?? null));
});
