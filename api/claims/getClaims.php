<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/claims/ClaimService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $service = new ClaimService($conn);
    return apiResponse(200, 'Kárügyek lekérve.', $service->list($_GET));
});
