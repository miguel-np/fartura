import { startStimulusApp } from '@symfony/stimulus-bundle';

import DynamicFormController from './controllers/dynamic_form_controller.js';

const app = startStimulusApp();
app.register('dynamic-form', DynamicFormController);

export { app };
