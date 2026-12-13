@extends ('layouts.admin-default')

@section ('page_title', 'Polls')

@section ('content')

<div class="row">
	<div class="col-lg-12">
		<h3 class="pb-2 mb-3 border-bottom">
			Polls - {{ $poll->name }}
			@if ($poll->hasEnded())
				<small> - Ended</small>
			@endif
		</h3>
		<ol class="breadcrumb">
			<li class="breadcrumb-item">
				<a href="/admin/polls/">Polls</a>
			</li>
			<li class="breadcrumb-item active">
				{{ $poll->name }}
			</li>
		</ol> 
	</div>
</div>

<div class="row">
	<div class="col-12 col-lg-8">
		@php
			$totalVotes = $poll->getTotalVotes();
		@endphp
		<div class="card mb-3">
			<div class="card-header d-flex justify-content-between align-items-center">
				<span><i class="fa fa-list fa-fw"></i> Results</span>
				<small class="text-body-secondary">
					{{ $totalVotes }} {{ Str::plural('vote', $totalVotes) }} from {{ $voters->count() }} {{ Str::plural('person', $voters->count()) }}
				</small>
			</div>
			<div class="card-body">
				<div class="table-responsive">
					<table class="table table-striped table-hover align-middle mb-0 poll-results">
						<thead>
							<tr>
								<th>Option</th>
								<th class="text-end">Votes</th>
								<th style="width: 35%;">Share</th>
								<th class="text-nowrap d-none d-md-table-cell">Added By</th>
								<th></th>
							</tr>
						</thead>
						<tbody>
							@foreach ($poll->options->reverse() as $option)
								@php
									$votes = $option->getTotalVotes();
									$percent = $totalVotes > 0 ? round($votes / $totalVotes * 100) : 0;
								@endphp
								<tr>
									<td class="text-break" style="min-width: 9rem;">
										@if ($option->getUrl())
											<a href="{{ $option->getUrl() }}" target="_blank" rel="noopener noreferrer">{{ $option->getShortName() }}</a>
										@else
											{{ $option->name }}
										@endif
									</td>
									<td class="text-end fw-semibold">{{ $votes }}</td>
									<td>
										<div class="d-flex align-items-center gap-2">
											<div class="progress flex-grow-1 d-none d-sm-flex" style="height: 10px;" role="progressbar" aria-label="{{ $option->name }} share" aria-valuenow="{{ $percent }}" aria-valuemin="0" aria-valuemax="100">
												<div class="progress-bar" style="width: {{ $percent }}%;"></div>
											</div>
											<span class="small text-body-secondary text-end" style="min-width: 3em;">{{ $percent }}%</span>
										</div>
									</td>
									<td class="d-none d-md-table-cell"><small>{{ $option->user?->username ?? 'Deleted user' }}</small></td>
									<td class="text-end">
										@if ($votes <= 0)
											{{ html()->form('POST', url('/admin/polls/' . $poll->slug . '/options/' . $option->id))->attribute('onsubmit', 'return ConfirmDelete()')->open() }}
												@method('DELETE')
												<button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
											</form>
										@endif
									</td>
								</tr>
							@endforeach
							@if ($poll->options->isEmpty())
								<tr><td colspan="5" class="text-body-secondary">No options yet.</td></tr>
							@endif
						</tbody>
					</table>
				</div>
			</div>
		</div>
		<div class="card mb-3">
			<div class="card-header">
				<i class="fa fa-users fa-fw"></i> Who Voted
			</div>
			<div class="card-body">
				@if ($voters->isEmpty())
					<p class="text-body-secondary mb-0">Nobody has voted yet.</p>
				@else
					<div class="table-responsive">
						<table class="table table-striped table-hover align-middle mb-0 poll-voters">
							<thead>
								<tr>
									<th>Voter</th>
									<th>Voted For</th>
									<th>When</th>
								</tr>
							</thead>
							<tbody>
								@foreach ($voters as $voter)
									<tr>
										<td>
											@if ($voter['user'])
												<a href="/admin/users/{{ $voter['user']->id }}">{{ $voter['user']->username }}</a>
												@if (trim($voter['user']->firstname . ' ' . $voter['user']->surname) !== '')
													<br><small class="text-body-secondary">{{ $voter['user']->firstname }} {{ $voter['user']->surname }}</small>
												@endif
											@else
												<span class="text-body-secondary">Deleted user</span>
											@endif
										</td>
										<td class="text-break" style="min-width: 9rem;">
											@foreach ($voter['options'] as $option)
												<div>{{ $option->getShortName() }}</div>
											@endforeach
										</td>
										<td class="text-nowrap"><small>{{ $voter['voted']?->format('j M Y, H:i') }}</small></td>
									</tr>
								@endforeach
							</tbody>
						</table>
					</div>
				@endif
			</div>
		</div>
	</div>
	<div class="col-12 col-lg-4">
		
		<div class="card">
			<div class="card-header">
				<i class="fa fa-pencil fa-fw"></i> Edit {{ $poll->name }}
			</div>
			<div class="card-body">
					{{ html()->label('Poll Link:', 'name') }}
				<a href="{{ url('/polls/' . $poll->slug) }}">
					{{ url('/polls/' . $poll->slug) }}
				</a>
				{{ html()->form('POST', url('/admin/polls/' . $poll->slug))->acceptsFiles()->open() }}
					<div class="mb-3">
						{{ html()->label('Name', 'name') }}
						{{ html()->text('name', $poll->name)->class('form-control') }}
					</div>
					<div class="mb-3">
						{{ html()->label('Description', 'description') }}
						{{ html()->textarea('description', $poll->description)->class('form-control')->rows('3') }}
					</div>
					<div class="mb-3">
						{{ html()->label('Status', 'status') }}
						{{ 
							html()->select('status', array(
									'draft'=>'Draft',
									'preview'=>'Preview',
									'published'=>'Published'
								), strtolower($poll->status))->class('form-select')
						}}
					</div>
					<div class="mb-3">
						{{ html()->label('Link to Event', 'event_id') }}
						{{ html()->select('event_id', Helpers::getEventNames('DESC', 0, true, false, $poll->event_id), $poll->event_id)->class('form-select') }}
					</div>
					<div class="mb-3">
						{{ html()->label('Voting Ends', 'end') }}
						{{ html()->input('datetime-local', 'end', $poll->end ? date('Y-m-d\TH:i', strtotime($poll->end)) : '')->class('form-control') }}
						<div class="form-text">Leave empty to keep the poll open until you end it. Clear it to reopen an ended poll.</div>
					</div>
					<div class="mb-3">
						{{ html()->label('Allow User to Add Options', 'allow_options_users') }} @if ($poll->allow_options_user) True @else False @endif
						<br>
						{{ html()->label('Allow User to Select Multiple Options', 'allow_options_multi') }} @if ($poll->allow_options_multi) True @else False @endif
					</div>
					<div class="mb-3">
						<button type="submit" class="btn btn-success w-100">Submit</button> 
					</div>
				</form>
				@if (!$poll->hasEnded())
					<div class="mb-3">
						{{ html()->form('POST', url('/admin/polls/' . $poll->slug . '/end'))->open() }}
							<button type="submit" class="btn btn-warning w-100">End Poll Now</button>
						</form>
					</div>
				@endif
				<hr>
				{{ html()->form('POST', url('/admin/polls/' . $poll->slug))->attribute('onsubmit', 'return ConfirmDelete()')->open() }}
					@method('DELETE')
					<button type="submit" class="btn btn-danger w-100">Delete</button>
				</form>
			</div>
		</div>
		@if (!$poll->hasEnded())
			<div class="card">
				<div class="card-header">
					<i class="fa fa-plus fa-fw"></i> Add Options
				</div>
				<div class="card-body">
					{{ html()->form('POST', url('/admin/polls/' . $poll->slug . '/options'))->acceptsFiles()->open() }}
						<div class="mb-3">
							@include ('layouts._partials._polls.add-options')
						</div>
						<button type="submit" class="btn btn-outline-secondary w-100">Submit</button> 
					</form>
				</div>
			</div>
		@endif
	</div>
</div>
 
@endsection