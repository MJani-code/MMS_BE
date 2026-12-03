<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/intlclaims/IntlClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $intlClaimId = $_GET['id'] ?? null;
    if ($intlClaimId === null) {
        throw new InvalidArgumentException('Hiányzó id paraméter.');
    }
    return apiResponse(200, 'Nemzetközi kárügy lekérve.', (new IntlClaimService($conn))->get($intlClaimId));
});
