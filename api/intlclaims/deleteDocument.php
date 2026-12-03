<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/intlclaims/IntlClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $body = apiJsonBody();
    $intlClaimId = $body['intlClaimId'] ?? null;
    $documentId = $body['documentId'] ?? null;
    if ($intlClaimId === null || $documentId === null) {
        throw new InvalidArgumentException('Hiányzó intlClaimId vagy documentId.');
    }
    return apiResponse(200, 'Jegyzőkönyv törölve.', (new IntlClaimService($conn))->deleteDocument($intlClaimId, $documentId, $user->userId ?? null));
});
