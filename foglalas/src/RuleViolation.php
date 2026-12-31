<?php
declare(strict_types=1);

/** Várható, a vendégnek megmutatható hiba. A getMessage() egy kód, pl. "full". */
final class RuleViolation extends RuntimeException {}
