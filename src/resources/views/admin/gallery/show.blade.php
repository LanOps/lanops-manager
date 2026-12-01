@extends ('layouts.admin-default')

@section ('page_title', 'Gallery')

@section ('content')

<div class="row">
	<div class="col-lg-12">
		<h3 class="pb-2 mb-3 border-bottom">Gallery - {{ $album->name }}</h3>
		<ol class="breadcrumb">
			<li class="breadcrumb-item">
				<a href="/admin/gallery">Gallery</a>
			</li>
			<li class="breadcrumb-item active">
				{{ $album->name }}
			</li>
		</ol> 
	</div>
</div>

<div class="row">
	<div class="col-lg-8">

		<div class="card">
			<div class="card-header">
				<i class="fa fa-image fa-fw"></i> Images
			</div>
			<div class="card-body">
				<div class="dataTable_wrapper">
					<table width="100%" class="table table-striped table-hover" id="dataTables-example">
						<thead>
							<tr>
								<th>Image</th>
								<th>Added</th>
								<th></th>
								<th></th>
							</tr>
						</thead>
						<tbody>
							@foreach ($images as $image)
								<tr>
									<td class="col-3">
										<img class="img-fluid img-thumbnail" src="{{ $image->getUrl('optimized') }}">
									</td>
									<td>
										{{ $image->created_at }}
									</td>
									<td width="20%">
										@if ($cover && $cover->id === $image->id)
											<span class="badge text-bg-success w-100 py-2"><i class="fa fa-star fa-fw"></i> Thumbnail</span>
										@else
											{{ html()->form('POST', url('/admin/gallery/' . $album->slug . '/' . $image->id . '/cover'))->open() }}
												<button type="submit" class="btn btn-outline-primary btn-sm w-100">Set as thumbnail</button>
											</form>
										@endif
									</td>
									{{ html()->form('POST', url('/admin/gallery/' . $album->slug . '/' . $image->id))->acceptsFiles()->attribute('onsubmit', 'return ConfirmDelete()')->open() }}
										@method('DELETE')
										<td width="15%">
											<button type="submit" class="btn btn-danger btn-sm w-100">Delete</button>
										</td>
									</form>
								</tr>
							@endforeach
						</tbody>
					</table>
				</div>
				<!-- /.table-responsive -->
			</div>
		</div>

	</div>
	<div class="col-lg-4">

		<div class="card">
			<div class="card-header">
				<i class="fa fa-star fa-fw"></i> Thumbnail
			</div>
			<div class="card-body">
				@if ($cover)
					<img class="img-fluid img-thumbnail d-block mx-auto mb-2" src="{{ $cover->getUrl('thumb') }}" alt="Album thumbnail" style="max-width: 200px;">
					@if ($album->isAlbumCover($cover))
						<p class="small text-muted mb-2">Picked by an admin. Shown on the public gallery.</p>
						{{ html()->form('POST', url('/admin/gallery/' . $album->slug . '/cover'))->open() }}
							@method('DELETE')
							<button type="submit" class="btn btn-outline-secondary btn-sm w-100">Use the first image instead</button>
						</form>
					@else
						<p class="small text-muted mb-0">The first image is used. Pick another with "Set as thumbnail".</p>
					@endif
				@else
					<p class="small text-muted mb-0">No images yet.</p>
				@endif
			</div>
		</div>

		<div class="card">
			<div class="card-header">
				<i class="fa fa-upload fa-fw"></i> Add Images
			</div>
			<div class="card-body">
				{{ html()->form('POST', url('/admin/gallery/' . $album->slug . '/upload'))->acceptsFiles()
					->attribute('id', 'gallery-upload-form')
					->attribute('data-gallery-upload', '1')
					->attribute('data-gallery-upload-url', url('/admin/gallery/' . $album->slug . '/file'))
					->open() }}
					{{ csrf_field() }}
					@if ($errors->has('images') || $errors->has('images.*'))
						<div class="alert alert-danger">
							<ul class="mb-0">
								@foreach (array_unique(array_merge($errors->get('images'), \Illuminate\Support\Arr::flatten($errors->get('images.*')))) as $error)
									<li>{{ $error }}</li>
								@endforeach
							</ul>
						</div>
					@endif
					<div class="d-none mb-3" data-upload-progress>
						<div class="progress" style="height: 1rem;">
							<div class="progress-bar" role="progressbar" style="width: 0%" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100" data-upload-bar></div>
						</div>
						<p class="small text-muted mt-2 mb-0" data-upload-status></p>
						<ul class="small text-danger mt-2 mb-0" data-upload-failures></ul>
						<div class="mt-2 d-none" data-upload-actions>
							<button type="button" class="btn btn-sm btn-outline-secondary d-none" data-upload-retry>Retry failed</button>
							<button type="button" class="btn btn-sm btn-outline-primary d-none" data-upload-reload>Reload to see uploaded images</button>
						</div>
					</div>
					<div class="mb-3">
						{{ html()->label('Select Images', 'images') }}
						{{ html()->file('images[]')->id('images')->class('form-control')->multiple()->accept('image/jpeg,image/png,image/gif,image/webp')->required() }}
						<p class="small text-muted mt-2 mb-0">You can select hundreds of images — they are uploaded one at a time, so large albums are fine.</p>
					</div>
					<button type="submit" class="btn btn-primary w-100">Upload</button>
				</form>
			</div>
		</div>
		<div class="card">
			<div class="card-header">
				<i class="fa fa-wrench fa-fw"></i> Settings
			</div>
			<div class="card-body">
				<div class="list-group">
					{{ html()->form('POST', url('/admin/gallery/' . $album->slug))->open() }}
						@if ($errors->any())
						  	<div class="alert alert-danger">
						        <ul>
						          	@foreach ($errors->all() as $error)
						            	<li>{{ $error }}</li>
						          	@endforeach
						        </ul>
						  	</div>
						@endif
						<div class="mb-3">
							{{ html()->label('Album Name', 'name') }}
							{{ html()->text('name', $album->name)->class('form-control') }}
						</div> 
						<div class="mb-3">
							{{ html()->label('Description', 'description') }}
							{{ html()->textarea('description', $album->description)->class('form-control')->rows('2') }}
						</div>
						<div class="row">
							<div class="col-lg-6 col-sm-12 mb-3">
								{{ html()->label('Status', 'status') }}
								{{ 
									html()->select('status', array(
											'draft'=>'Draft',
											'published'=>'Published',
										), strtolower($album->status))->class('form-select')
								}}
							</div>
							 <div class="col-lg-6 col-sm-12 mb-3">
								{{ html()->label('Event', 'event_id') }}
								{{ html()->select('event_id', Helpers::getEventNames('DESC', 0), strtolower($album->event_id))->class('form-select') }}
							</div>
						</div>
						<button type="submit" class="btn btn-success w-100">Submit</button>
					</form>
					<hr>
					{{ html()->form('POST', url('/admin/gallery/' . $album->slug))->attribute('onsubmit', 'return ConfirmDelete()')->open() }}
						@method('DELETE')
						<button type="submit" class="btn btn-danger w-100">Delete</button>
					</form>
				</div>
			</div>
		</div>

	</div>
</div>

@endsection