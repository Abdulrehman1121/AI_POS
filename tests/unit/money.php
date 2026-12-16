<?php
require __DIR__.'/../../apps/backend/app/Support/DomainException.php';
require __DIR__.'/../../apps/backend/app/Support/Money.php';
use App\Support\Money;
$cases=[['tax',Money::applyBps(10000,1500),1500],['inclusive',Money::splitInclusive(11500,1500),['net'=>10000,'tax'=>1500]],['round',Money::divRound(5,2),3],['negative',Money::applyBps(-10000,1500),-1500],['format',Money::format(123456),'PKR 1,234.56']];
foreach($cases as [$name,$actual,$expected]){if($actual!==$expected){fwrite(STDERR,"FAIL $name\n");exit(1);}echo "PASS $name\n";}
