document.addEventListener('DOMContentLoaded', () => {
    const doctorTypeSelect = document.getElementById('doctor_type');
    const visitingFields = document.getElementById('visiting_fields');

    if (doctorTypeSelect && visitingFields) {
        const toggleVisitingFields = () => {
            visitingFields.style.display = doctorTypeSelect.value === 'visiting' ? 'block' : 'none';
        };
        toggleVisitingFields();
        doctorTypeSelect.addEventListener('change', toggleVisitingFields);
    }
});