<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Receipt inspection
    |--------------------------------------------------------------------------
    |
    | A player paying by GCash or Maya uploads the confirmation screenshot. The
    | app reads the text on the device (no AI service, no key) and posts it with
    | the image; these settings decide how strictly the server checks that text
    | and the image before a receipt is allowed into the staff queue.
    |
    */

    // Shortest edge a screenshot may have, in pixels.
    'min_edge' => 480,

    // Score out of 9 a receipt needs to pass: brand (2), amount (2), reference
    // (2), payee (1), matching total (1) and a date (1). The brand, an amount
    // and a reference are mandatory before the score is even counted.
    'min_score' => 6,

    // The receipt may be over the booking total; anything this far under it is
    // refused. In pesos.
    'amount_tolerance' => 1.00,

    // Share of the image one colour must cover: a phone screenshot is a flat
    // page with text on it, a photograph is not.
    'min_flatness' => 0.25,

    // Optional server-side OCR. When this points at a Tesseract executable the
    // server reads the screenshot itself and ignores the text the app sent; no
    // API key is involved. Null keeps the app's text (the staff review is the
    // real gate either way).
    'tesseract_path' => env('TESSERACT_PATH'),

    // How much of the extracted text is kept with the receipt for staff.
    'max_text_length' => 8000,

];
