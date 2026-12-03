<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/intlclaims/IntlClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    return apiResponse(200, 'Árfolyamok lekérve.', (new IntlClaimService($conn))->listExchangeRates($_GET));
});
