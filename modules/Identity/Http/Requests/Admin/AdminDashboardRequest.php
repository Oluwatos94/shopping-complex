<?php

declare(strict_types=1);

namespace ModulesShoppingComplex\Identity\Http\Requests\Admin;

use Carbon\CarbonImmutable;
use ModulesShoppingComplex\Shared\Http\Requests\BaseFormRequest;
use ModulesShoppingComplex\Shared\Support\ReportPeriods;

class AdminDashboardRequest extends BaseFormRequest
{
    private const EARLIEST = '2020-01-01';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $today = ReportPeriods::today()->toDateString();

        return [
            'from' => ['required_with:to', 'date_format:Y-m-d', 'after_or_equal:'.self::EARLIEST, 'before_or_equal:'.$today],
            'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.$today],
        ];
    }

    /**
     * Defaults to the month so far.
     */
    public function from(): CarbonImmutable
    {
        $from = $this->validated('from');

        return $from !== null ? ReportPeriods::day($from) : ReportPeriods::today()->startOfMonth();
    }

    /**
     * The last day counted, inclusive.
     */
    public function to(): CarbonImmutable
    {
        $to = $this->validated('to');

        return $to !== null ? ReportPeriods::day($to) : ReportPeriods::today();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'from.required_with' => 'Choose a start date as well as an end date.',
            'to.required_with' => 'Choose an end date as well as a start date.',
            'from.after_or_equal' => 'The start date cannot be before '.self::EARLIEST.'.',
            'from.before_or_equal' => 'The start date cannot be in the future.',
            'to.after_or_equal' => 'The end date cannot be before the start date.',
            'to.before_or_equal' => 'The end date cannot be in the future.',
        ];
    }
}
