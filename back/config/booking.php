<?php

return [

    /*
    | Minimum hours between "now" and the start of a booking for a client to
    | cancel it. Admin cancellations ignore it.
    */
    'cancel_hours_ahead' => (int) env('BOOKING_CANCEL_HOURS_AHEAD', 24),

];
