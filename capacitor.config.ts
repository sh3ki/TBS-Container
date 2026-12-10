import type { CapacitorConfig } from '@capacitor/cli';

const config: CapacitorConfig = {
    appId: 'com.tbs.queue',
    appName: 'TBS QUEUE',
    webDir: 'public/build',
    server: {
        url: 'https://tbscontainermnl.com/queue',
        cleartext: false,
        androidScheme: 'https',
    },
};

export default config;
