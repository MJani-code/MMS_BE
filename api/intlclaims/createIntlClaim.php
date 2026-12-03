<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/intlclaims/IntlClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $claim = (new IntlClaimService($conn))->create(apiJsonBody(), $user->userId ?? null);
    return apiResponse(201, 'Nemzetközi kárügy létrehozva.', $claim);
});
