<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/intlclaims/IntlClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $body = apiJsonBody();
    $intlClaimId = $body['intlClaimId'] ?? null;
    unset($body['intlClaimId']);
    if ($intlClaimId === null) {
        throw new InvalidArgumentException('Hiányzó intlClaimId.');
    }
    $liability = (new IntlClaimService($conn))->createLiability($intlClaimId, $body, $user->userId ?? null);
    return apiResponse(201, 'Felelős fél hozzáadva.', $liability);
});
