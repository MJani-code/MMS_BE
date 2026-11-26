<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/complaints/ComplaintService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    $body = apiJsonBody();
    $complaintId = $body['complaintId'] ?? null;
    $financeId = $body['financeId'] ?? null;
    if ($complaintId === null || $financeId === null) {
        throw new InvalidArgumentException('Hiányzó complaintId vagy financeId.');
    }
    return apiResponse(200, 'Pénzügyi tétel törölve.', (new ComplaintService($conn))->deleteFinance($complaintId, $financeId, $user->userId ?? null));
});
