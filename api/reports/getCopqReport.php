<?php
require('../../inc/conn.php');
require('../user/auth/auth.php');
require('../../functions/api/ApiSupport.php');
require('../../functions/reports/CopqReportService.php');

apiRunAuthenticated($conn, 17, function ($user) use ($conn) {
    return apiResponse(200, 'CoPQ riport lekérve.', (new CopqReportService($conn))->getReport($_GET));
});
