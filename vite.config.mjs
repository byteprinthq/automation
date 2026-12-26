import { defineExtensionConfig } from '@pterodactyl/sdk/vite';
import { words } from './scripts/lang.mjs';

export default defineExtensionConfig({ entry: 'src/index.tsx', plugins: [words()] });
