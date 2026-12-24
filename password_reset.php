<?php
// The legacy email reset uses predictable tokens and changes passwords via
// GET. Fail closed until the original workflow is securely repaired.
http_response_code(503);
exit('Password reset is temporarily unavailable. Contact the site administrator.');
