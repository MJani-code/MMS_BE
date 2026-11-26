<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/complaints/ComplaintService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $complaint = (new ComplaintService($conn))->create(apiJsonBody(), $user->userId ?? null);
    return apiResponse(201, 'Reklamáció létrehozva.', $complaint);
});
