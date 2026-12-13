<?php

namespace App\Support\Payment;

/** Raised only while preparing the initial payload, before any provider I/O. */
final class KeepzSplitUnavailable extends \RuntimeException {}
