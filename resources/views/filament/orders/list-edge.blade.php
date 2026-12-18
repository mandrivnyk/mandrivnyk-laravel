{{-- P-241: the right edge of the list; pulled with the mouse, the width is kept by ListOrders::storeListWidth(). --}}
<div class="adm-ord-list-edge" :class="{ 'adm-ord-list-edge--pulled': pulling }" title="{{ __('Потягніть, щоб змінити ширину списку') }}"
     @pointerdown.prevent="start($event)" @pointermove="move($event)" @pointerup="end()" @pointercancel="end()"></div>
