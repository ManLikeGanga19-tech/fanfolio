// Filament panels (/admin, /studio).
import { initStudioUpload } from './studio-upload';
import { syncTimezone } from './timezone';

syncTimezone();
initStudioUpload();
