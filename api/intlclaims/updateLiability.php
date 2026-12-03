<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/intlclaims/IntlClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $body = apiJsonBody();
    $intlClaimId = $body['intlClaimId'] ?? null;
    $liabilityId = $body['liabilityId'] ?? null;
    unset($body['intlClaimId'], $body['liabilityId']);
    if ($intlClaimId === null || $liabilityId === null) {
        throw new InvalidArgumentException('Hiányzó intlClaimId vagy liabilityId.');
    }
    $liability = (new IntlClaimService($conn))->updateLiability($intlClaimId, $liabilityId, $body, $user->userId ?? null);
    return apiResponse(200, 'Felelős fél frissítve.', $liability);
});
