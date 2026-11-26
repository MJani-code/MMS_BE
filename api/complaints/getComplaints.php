<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/complaints/ComplaintService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    return apiResponse(200, 'Reklamációk lekérve.', (new ComplaintService($conn))->list($_GET));
});
