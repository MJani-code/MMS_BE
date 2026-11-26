<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/claims/ClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $claim = (new ClaimService($conn))->create(apiJsonBody(), $user->userId ?? null);
    return apiResponse(201, 'Kárügy létrehozva.', $claim);
});
