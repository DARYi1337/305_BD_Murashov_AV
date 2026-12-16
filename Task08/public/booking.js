const filters = document.querySelector('#booking-filters');

if (filters) {
    const service = filters.elements.namedItem('service_id');
    const mechanic = filters.elements.namedItem('mechanic_id');
    const date = filters.elements.namedItem('date');

    service.addEventListener('change', () => {
        if (mechanic) mechanic.value = '';
        if (date) date.value = '';
        filters.requestSubmit();
    });
    mechanic?.addEventListener('change', () => {
        if (date) date.value = '';
        filters.requestSubmit();
    });
    date?.addEventListener('change', () => filters.requestSubmit());
}
