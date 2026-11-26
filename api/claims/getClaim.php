<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/claims/ClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $claimId = $_GET['id'] ?? null;
    if ($claimId === null) {
        throw new InvalidArgumentException('Hiányzó id paraméter.');
    }
    return apiResponse(200, 'Kárügy lekérve.', (new ClaimService($conn))->get($claimId));
});
