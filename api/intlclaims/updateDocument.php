<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/intlclaims/IntlClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $body = apiJsonBody();
    $intlClaimId = $body['intlClaimId'] ?? null;
    $documentId = $body['documentId'] ?? null;
    unset($body['intlClaimId'], $body['documentId']);
    if ($intlClaimId === null || $documentId === null) {
        throw new InvalidArgumentException('Hiányzó intlClaimId vagy documentId.');
    }
    $document = (new IntlClaimService($conn))->updateDocument($intlClaimId, $documentId, $body, $user->userId ?? null);
    return apiResponse(200, 'Jegyzőkönyv frissítve.', $document);
});
