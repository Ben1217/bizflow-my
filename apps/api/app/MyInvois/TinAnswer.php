<?php

namespace App\MyInvois;

/**
 * What LHDN answered about a TIN and an ID.
 */
enum TinAnswer
{
    case Match;
    // LHDN cannot find the two together, or considers them invalid.
    case NoMatch;
    // The TIN or the ID is not written as LHDN expects.
    case WrongFormat;
    case TokenRefused;
    // The answer says nothing about the TIN.
    case Unknown;
}
