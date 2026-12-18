<?php

declare(strict_types=1);

namespace App\Modules\Leads;

/**
 * Knows the US states and territories and Canadian provinces, and which state a North American phone number belongs to by
 * its area code. A lead's state decides its calling hours, so a value that is not a real state ("State", "N/A", a column
 * heading that slipped in) must never be taken for one.
 */
final class UsStates
{
    private const CODES = ['AL', 'AK', 'AZ', 'AR', 'CA', 'CO', 'CT', 'DE', 'DC', 'FL', 'GA', 'HI', 'ID', 'IL', 'IN', 'IA', 'KS', 'KY', 'LA', 'ME', 'MD', 'MA', 'MI', 'MN', 'MS', 'MO',
        'MT', 'NE', 'NV', 'NH', 'NJ', 'NM', 'NY', 'NC', 'ND', 'OH', 'OK', 'OR', 'PA', 'RI', 'SC', 'SD', 'TN', 'TX', 'UT', 'VT', 'VA', 'WA', 'WV', 'WI', 'WY',
        'PR', 'VI', 'GU', 'AS', 'MP', 'AB', 'BC', 'MB', 'NB', 'NL', 'NS', 'NT', 'NU', 'ON', 'PE', 'QC', 'SK', 'YT'];

    private const NAMES = ['ALABAMA' => 'AL', 'ALASKA' => 'AK', 'ARIZONA' => 'AZ', 'ARKANSAS' => 'AR', 'CALIFORNIA' => 'CA', 'COLORADO' => 'CO', 'CONNECTICUT' => 'CT', 'DELAWARE' => 'DE',
        'DISTRICT OF COLUMBIA' => 'DC', 'FLORIDA' => 'FL', 'GEORGIA' => 'GA', 'HAWAII' => 'HI', 'IDAHO' => 'ID', 'ILLINOIS' => 'IL', 'INDIANA' => 'IN', 'IOWA' => 'IA', 'KANSAS' => 'KS',
        'KENTUCKY' => 'KY', 'LOUISIANA' => 'LA', 'MAINE' => 'ME', 'MARYLAND' => 'MD', 'MASSACHUSETTS' => 'MA', 'MICHIGAN' => 'MI', 'MINNESOTA' => 'MN', 'MISSISSIPPI' => 'MS', 'MISSOURI' => 'MO',
        'MONTANA' => 'MT', 'NEBRASKA' => 'NE', 'NEVADA' => 'NV', 'NEW HAMPSHIRE' => 'NH', 'NEW JERSEY' => 'NJ', 'NEW MEXICO' => 'NM', 'NEW YORK' => 'NY', 'NORTH CAROLINA' => 'NC',
        'NORTH DAKOTA' => 'ND', 'OHIO' => 'OH', 'OKLAHOMA' => 'OK', 'OREGON' => 'OR', 'PENNSYLVANIA' => 'PA', 'RHODE ISLAND' => 'RI', 'SOUTH CAROLINA' => 'SC', 'SOUTH DAKOTA' => 'SD',
        'TENNESSEE' => 'TN', 'TEXAS' => 'TX', 'UTAH' => 'UT', 'VERMONT' => 'VT', 'VIRGINIA' => 'VA', 'WASHINGTON' => 'WA', 'WEST VIRGINIA' => 'WV', 'WISCONSIN' => 'WI', 'WYOMING' => 'WY',
        'PUERTO RICO' => 'PR', 'GUAM' => 'GU'];

    /** Geographic area codes by state (toll-free and unassigned codes are not listed, so they give no state). */
    private const AREA_CODES = [
        'AL' => '205 251 256 334 659 938', 'AK' => '907', 'AZ' => '480 520 602 623 928', 'AR' => '479 501 870',
        'CA' => '209 213 279 310 323 341 350 369 408 415 424 442 510 530 559 562 619 626 628 650 657 661 669 707 714 747 760 764 805 818 820 831 840 858 909 916 925 949 951',
        'CO' => '303 719 720 970 983', 'CT' => '203 475 860 959', 'DE' => '302', 'DC' => '202 771',
        'FL' => '239 305 321 324 352 386 407 448 561 645 656 689 727 754 772 786 813 850 863 904 941 954',
        'GA' => '229 404 470 478 678 706 762 770 912 943', 'HI' => '808', 'ID' => '208 986',
        'IL' => '217 224 309 312 331 447 464 618 630 708 773 779 815 847 872', 'IN' => '219 260 317 463 574 765 812 930', 'IA' => '319 515 563 641 712',
        'KS' => '316 620 785 913', 'KY' => '270 364 502 606 859', 'LA' => '225 318 337 504 985', 'ME' => '207', 'MD' => '227 240 301 410 443 667',
        'MA' => '339 351 413 508 617 774 781 857 978', 'MI' => '231 248 269 313 517 586 616 734 810 906 947 989', 'MN' => '218 320 507 612 651 763 952',
        'MS' => '228 601 662 769', 'MO' => '314 417 573 636 660 816 975', 'MT' => '406', 'NE' => '308 402 531', 'NV' => '702 725 775', 'NH' => '603',
        'NJ' => '201 551 609 640 732 848 856 862 908 973', 'NM' => '505 575', 'NY' => '212 315 332 347 363 516 518 585 607 631 646 680 716 718 838 845 914 917 929 934',
        'NC' => '252 336 704 743 828 910 919 980 984', 'ND' => '701', 'OH' => '216 220 234 330 380 419 440 513 567 614 740 937', 'OK' => '405 539 572 580 918',
        'OR' => '458 503 541 971', 'PA' => '215 223 267 272 412 445 484 570 610 717 724 814 835 878', 'RI' => '401', 'SC' => '803 821 839 843 854 864', 'SD' => '605',
        'TN' => '423 615 629 731 865 901 931',
        'TX' => '210 214 254 281 325 346 361 409 430 432 469 512 682 713 726 737 806 817 830 832 903 915 936 940 956 972 979',
        'UT' => '385 435 801', 'VT' => '802', 'VA' => '276 434 540 571 703 757 804 948', 'WA' => '206 253 360 425 509 564', 'WV' => '304 681',
        'WI' => '262 274 414 534 608 715 920', 'WY' => '307', 'PR' => '787 939', 'VI' => '340', 'GU' => '671',
    ];

    /** @var array<string, string>|null area code => state */
    private static ?array $byAreaCode = null;

    /** @return list<string> */
    public static function codes(): array
    {
        return self::CODES;
    }

    /** @return list<string> the full names, upper case */
    public static function names(): array
    {
        return array_keys(self::NAMES);
    }

    /** The two-letter code for a state written as a code or a full name; null when it is neither ("State", "N/A", text). */
    public static function normalise(?string $value): ?string
    {
        $key = strtoupper(trim((string) $value));
        if ($key === '') {
            return null;
        }
        if (in_array($key, self::CODES, true)) {
            return $key;
        }

        return self::NAMES[$key] ?? null;
    }

    /** The state of a North American number by its area code (10 digits, or 11 with the leading 1); null when it has none. */
    public static function fromPhone(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) === 11 && $digits[0] === '1') {
            $digits = substr($digits, 1);
        }
        if (strlen($digits) !== 10) {
            return null;
        }
        if (self::$byAreaCode === null) {
            self::$byAreaCode = [];
            foreach (self::AREA_CODES as $state => $codes) {
                foreach (explode(' ', $codes) as $code) {
                    self::$byAreaCode[$code] = $state;
                }
            }
        }

        return self::$byAreaCode[substr($digits, 0, 3)] ?? null;
    }
}
