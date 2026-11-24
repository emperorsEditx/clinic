<?php

namespace Tests\Feature\Desktop;

use App\Models\LaboratoryReport;
use App\Models\LaboratoryRequest;
use App\Models\LaboratoryTest as LabTest;
use App\Models\Patient;
use App\Models\User;
use App\Providers\NativeAppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Downloads, previews and printing inside the desktop window. Electron shows its native Save dialog for
 * attachment responses and opens target="_blank" links in child windows, so these tests pin down the
 * response shapes the desktop shell relies on.
 */
class DesktopDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private User $doctor;

    private User $lab;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        config(['clinic.desktop' => true]);
        $this->seedRoles();
        Storage::fake('local');
        $this->doctor = $this->doctor();
        $this->lab = $this->labTech();
        $this->patient = $this->patient();
    }

    public function test_main_window_enables_the_pdf_viewer_and_hides_dev_tools_in_production(): void
    {
        config(['app.debug' => false]);
        // Window::fake() needs webmozart/assert (not installed), so run the real window manager against
        // a faked Electron API and inspect the window/open payload it sends.
        Http::fake();

        (new NativeAppServiceProvider)->boot();

        Http::assertSent(function (Request $request) {
            if (! str_ends_with($request->url(), 'window/open')) {
                return false;
            }
            $this->assertSame('main', $request['id']);
            $this->assertTrue($request['webPreferences']['plugins']);
            $this->assertFalse($request['webPreferences']['devTools']);

            return true;
        });
    }

    public function test_lab_report_upload_preview_and_download(): void
    {
        $report = $this->uploadReport();
        Storage::disk('local')->assertExists($report->file_path);

        $preview = $this->actingAs($this->doctor)->get(route('laboratory.reports.download', [$report, 'inline' => 1]))->assertOk();
        $this->assertStringStartsWith('inline', (string) $preview->headers->get('Content-Disposition'));

        $download = $this->actingAs($this->doctor)->get(route('laboratory.reports.download', $report))->assertOk();
        $this->assertStringStartsWith('attachment', (string) $download->headers->get('Content-Disposition'));
    }

    public function test_pdfs_open_inline_for_the_viewer_and_exports_download(): void
    {
        $history = $this->actingAs($this->doctor)->get(route('patients.history-pdf', $this->patient))->assertOk();
        $this->assertSame('application/pdf', $history->headers->get('Content-Type'));
        $this->assertStringNotContainsString('attachment', (string) $history->headers->get('Content-Disposition'));

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('reports.export', ['appointments', 'xlsx']))->assertOk()->assertDownload();
        $this->actingAs($admin)->get(route('reports.export', ['appointments', 'csv']))->assertOk()->assertDownload();
    }

    public function test_print_pages_render_with_auto_print(): void
    {
        $this->actingAs($this->receptionist())->get(route('patients.print', $this->patient))
            ->assertOk()->assertSee('window.print()', false)->assertSee($this->patient->full_name);
    }

    private function uploadReport(): LaboratoryReport
    {
        $test = LabTest::query()->first();
        $this->actingAs($this->doctor)->post(route('laboratory.requests.store'), [
            'patient_id' => $this->patient->id, 'laboratory_test_id' => $test->id, 'priority' => 'routine',
        ])->assertRedirect();
        $req = LaboratoryRequest::query()->latest('id')->firstOrFail();

        $this->actingAs($this->lab)->post(route('laboratory.requests.upload', $req), [
            'report_date' => today()->toDateString(), 'laboratory_name' => 'City Lab', 'result_summary' => 'Normal',
            'file' => UploadedFile::fake()->create('result.pdf', 120, 'application/pdf'),
        ])->assertRedirect();

        return LaboratoryReport::query()->latest('id')->firstOrFail();
    }
}
