declare module 'virtual:words' {
    const words: Record<string, () => Promise<unknown>>;
    export default words;
}
