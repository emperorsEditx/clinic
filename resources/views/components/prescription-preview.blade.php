{{-- Opens the finished prescription right after it is finalised. Set by ->with('print_prescription', $id). --}}
@props(['rx'])
<x-modal name="prescription-ready" :title="'Prescription '.$rx->prescription_number.' is ready'" max-width="max-w-5xl" show>
    <iframe src="{{ route('prescriptions.pdf', $rx) }}" title="Prescription {{ $rx->prescription_number }}" class="w-full rounded-lg border border-slate-200" style="height: 68vh"></iframe>
    <div class="mt-4 flex justify-end gap-2">
        <button type="button" class="btn btn-ghost" x-on:click="open = false">Close</button>
        <a href="{{ route('prescriptions.pdf', [$rx, 'download' => 1]) }}" class="btn btn-secondary"><x-icon name="download" /> Download</a>
        <a href="{{ route('prescriptions.pdf', $rx) }}" target="_blank" class="btn btn-primary"><x-icon name="printer" /> Open to print</a>
    </div>
</x-modal>
