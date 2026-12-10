<?php

declare(strict_types=1);

namespace App\Livewire\Parking;

use App\Enums\ParkingReportCategory;
use App\Livewire\Parking\Concerns\ParkingResident;
use App\Models\ParkingReport;
use App\Models\ParkingReportReporter;
use App\Services\Parking\ParkingReportResult;
use App\Services\Parking\ProblemReportService;
use App\Tenancy\CurrentBuilding;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Throwable;

/**
 * "Ziņot par pārkāpumu" (PARK-021, round 5; house toggle parking_features.problem_reports, OFF by default): plate,
 * a short free-text place, a category and an optional photo (re-encoded to JPEG, EXIF/GPS stripped, deleted after 90
 * days). The answer is ALWAYS the neutral "Paldies, ziņojums nodots" — never registered / not registered; the same car
 * reported again the same day becomes "+1" on one row. Who reported is visible only to the parking officer / admin.
 * "Mani ziņojumi" shows the reporter's own reports: day, category and a neutral state.
 */
#[Layout('layouts::app')]
final class ReportProblem extends Component
{
    use ParkingResident;
    use WithFileUploads;

    public string $category = '';

    public string $place = '';

    /** @var TemporaryUploadedFile|null */
    public $photo = null;

    #[Locked]
    public ?string $state = null;

    #[Locked]
    public bool $photoDropped = false;

    #[Locked]
    public ?string $photoError = null;

    #[Locked]
    public ?string $textError = null;

    #[Locked]
    public ?int $retryAfter = null;

    public function mount(): void
    {
        abort_unless(CurrentBuilding::get()->settings->parkingFeature('problem_reports'), 404);
    }

    public function setCategory(string $category): void
    {
        $case = ParkingReportCategory::tryFrom($category);
        $this->category = $case !== null && in_array($case, ParkingReportCategory::problem(), true) ? $case->value : '';
    }

    public function updatedPhoto(): void
    {
        $this->photoError = null;

        try {
            $this->validate(['photo' => ['nullable', 'file', 'max:8192']]);
        } catch (Throwable) {
            $this->removePhoto();
            $this->photoError = 'size';
        }
    }

    public function removePhoto(): void
    {
        if ($this->photo instanceof TemporaryUploadedFile) {
            $this->photo->delete();
        }
        $this->photo = null;
    }

    public function submit(string $plate = ''): void
    {
        Gate::authorize('create', ParkingReport::class);
        $apartment = $this->myApartment();
        abort_if($apartment === null, 403);

        $this->textError = null;
        $category = ParkingReportCategory::tryFrom($this->category);
        if ($category === null) {
            $this->state = 'no_category';

            return;
        }

        $path = $this->photo instanceof TemporaryUploadedFile ? $this->photo->getRealPath() : null;
        $result = app(ProblemReportService::class)->submit($this->user(), $apartment, $plate, $category, $this->place, is_string($path) && $path !== '' ? $path : null);

        $this->photoError = $result->status === ParkingReportResult::PHOTO_REJECTED ? $result->photoReason : null;
        $this->retryAfter = $result->status === ParkingReportResult::RATE_LIMITED ? $result->retryAfter : null;
        $this->textError = $result->textError;
        $this->state = $result->status;
        $this->photoDropped = $result->photoDropped;

        if ($result->status === ParkingReportResult::SUBMITTED) {
            $this->removePhoto();
            $this->place = '';
        }
    }

    public function again(): void
    {
        $this->reset('state', 'photoDropped', 'photoError', 'textError', 'category');
    }

    public function render(): View
    {
        $mine = ParkingReportReporter::query()->where('user_id', $this->user()->id)->where('via', 'report')
            ->with('report:id,building_id,category,status,report_day')
            ->orderByDesc('created_at')->limit(10)->get();

        return view('livewire.parking.report-problem', [
            'building' => CurrentBuilding::get(),
            'canReport' => Gate::allows('create', ParkingReport::class) && $this->myApartment() !== null,
            'categories' => ParkingReportCategory::problem(),
            'mine' => $mine,
        ])->title(__('neighbours.report.title'));
    }
}
