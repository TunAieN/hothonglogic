<?php
// Isolated compatibility mock. No Laravel/DB bootstrap or financial writer.
require dirname(__DIR__).'/logistics-backend/vendor/autoload.php';
Illuminate\Support\Facades\Schema::swap(new class{public function hasColumn(...$args){return false;}});
try{
 (new App\Services\Payments\ManualPaymentReceiptService)->confirm(0,[],function(){throw new RuntimeException('Writer must not be reached');});
 throw new RuntimeException('Missing-schema guard did not reject');
}catch(App\Exceptions\ManualPaymentException $e){
 if($e->getStatusCode()!==503)throw new RuntimeException('Expected missing-schema503');
 echo 'PASS: missing schema fails503 before DB/financial writer; keep migration3310 unexecuted';
}
