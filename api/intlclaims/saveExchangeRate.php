<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/intlclaims/IntlClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $rate = (new IntlClaimService($conn))->saveExchangeRate(apiJsonBody(), $user->userId ?? null);
    return apiResponse(200, 'Árfolyam mentve.', $rate);
});
