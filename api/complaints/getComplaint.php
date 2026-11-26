<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/complaints/ComplaintService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $complaintId = $_GET['id'] ?? null;
    if ($complaintId === null) {
        throw new InvalidArgumentException('Hiányzó id paraméter.');
    }
    return apiResponse(200, 'Reklamáció lekérve.', (new ComplaintService($conn))->get($complaintId));
});
